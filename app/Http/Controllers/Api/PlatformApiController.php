<?php

namespace App\Http\Controllers\Api;

use App\Domain\Shared\DomainException;
use App\Domain\Telegram\Models\TelegramBot;
use App\Domain\Telegram\TelegramClient;
use App\Domain\Tenancy\IndustryTemplates;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\Models\Organization;
use App\Domain\Tenancy\Models\SubscriptionPayment;
use App\Domain\Tenancy\OrganizationService;
use App\Domain\Tenancy\Role;
use App\Domain\Tenancy\StaffService;
use App\Domain\Tenancy\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Super Admin: the platform operator's view across tenants. Opens businesses,
 * sets the platform fee, and registers Telegram bots. It deliberately does
 * not read inside a tenant: no customers, bookings or payments are exposed here.
 */
class PlatformApiController
{
    public function __construct(private readonly SubscriptionService $subscriptions) {}

    public function show(Request $request): JsonResponse
    {
        $this->authorizeOperator($request);
        $counts = fn (string $table) => DB::table($table)->selectRaw('organization_id, count(*) as total')->groupBy('organization_id')->pluck('total', 'organization_id');
        $branches = $counts('branches');
        $staff = $counts('memberships');
        $bookings = $counts('bookings');

        return response()->json([
            'customer_payments' => (bool) config('payments.customer_payments'),
            'industries' => app(IndustryTemplates::class)->catalogue(app()->getLocale()),
            'organizations' => Organization::orderBy('name')->get()->map(fn (Organization $org) => $this->presentOrganization($org) + [
                'branches' => (int) ($branches[$org->id] ?? 0),
                'staff' => (int) ($staff[$org->id] ?? 0),
                'bookings' => (int) ($bookings[$org->id] ?? 0),
            ]),
            'bots' => TelegramBot::with('organization')->orderBy('id')->get()->map(fn (TelegramBot $bot) => $this->presentBot($bot)),
        ]);
    }

    public function storeOrganization(Request $request, OrganizationService $organizations, IndustryTemplates $templates): JsonResponse
    {
        $this->authorizeOperator($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/'],
            'owner_name' => ['required', 'string', 'max:120'],
            'owner_email' => ['required', 'email', 'max:255'],
            'timezone' => ['required', 'timezone:all'],
            'default_locale' => ['required', Rule::in(['uz', 'ru', 'en'])],
            'industry' => ['nullable', Rule::in($templates->keys())],
        ], ['slug.regex' => 'The short name may contain only lowercase letters, digits and single hyphens.']);

        $opened = $organizations->open($data['name'], $data['slug'], $data['owner_name'], $data['owner_email'], $data['timezone'], $data['default_locale'], $data['industry'] ?? null);

        // As with staff added by an owner: the temporary password is in this one response only.
        return response()->json([
            'organization' => $this->presentOrganization($opened['organization']),
            'owner_email' => Str::lower($data['owner_email']),
            'temporary_password' => $opened['temporary_password'],
        ], 201);
    }

    /** Set what the business pays for the platform: free, or a monthly price. */
    public function updateOrganization(Request $request, int $organizationId): JsonResponse
    {
        $this->authorizeOperator($request);
        $organization = $this->organization($organizationId);
        $data = $request->validate([
            'billing_plan' => ['required', Rule::in([SubscriptionService::FREE, SubscriptionService::PAID])],
            'billing_price_minor' => ['required', 'integer', 'min:0'],
            'platform_fee_bps' => ['sometimes', 'integer', 'between:0,10000'],
        ], [], ['billing_price_minor' => 'monthly price', 'platform_fee_bps' => 'platform fee']);

        $this->subscriptions->setPlan($organization, $data['billing_plan'], $data['billing_price_minor']);
        if (isset($data['platform_fee_bps'])) {
            $organization->update(['platform_fee_bps' => $data['platform_fee_bps']]);
        }

        return response()->json(['organization' => $this->presentOrganization($organization)]);
    }

    /** The business has paid the platform: record it and extend its paid period. */
    public function storeSubscriptionPayment(Request $request, int $organizationId): JsonResponse
    {
        $this->authorizeOperator($request);
        $organization = $this->organization($organizationId);
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1'],
            'months' => ['required', 'integer', 'between:1,36'],
            'method' => ['required', Rule::in(['bank_transfer', 'cash', 'card', 'other'])],
            'note' => ['nullable', 'string', 'max:255'],
        ], [], ['amount_minor' => 'amount']);

        $payment = $this->subscriptions->recordPayment($organization, $data['amount_minor'], $data['months'], $data['method'], $request->user(), $data['note'] ?? null);

        return response()->json([
            'payment' => $payment->only(['amount_minor', 'currency', 'months', 'method', 'note']) + [
                'period_from' => $payment->period_from->format('Y-m-d'), 'period_to' => $payment->period_to->format('Y-m-d'),
            ],
            'organization' => $this->presentOrganization($organization->refresh()),
        ], 201);
    }

    /** An owner forgot their password: the operator issues a new temporary one, shown once. */
    public function resetOwnerPassword(Request $request, int $organizationId, StaffService $staff): JsonResponse
    {
        $this->authorizeOperator($request);
        $organization = $this->organization($organizationId);
        $data = $request->validate(['email' => ['required', 'email']]);
        $membership = Membership::with('user')->where('organization_id', $organization->id)->where('role', Role::Owner)->where('is_active', true)
            ->whereHas('user', fn ($q) => $q->where('email', Str::lower($data['email'])))->first()
            ?? throw new DomainException('membership.not_found', 'This business has no active owner with that email.', 404);

        return response()->json(['email' => $membership->user->email, 'temporary_password' => $staff->issueNewPassword($membership, byPlatformOperator: true)]);
    }

    /** Register a bot the platform operates. The webhook secret is generated here and never leaves the server except to Telegram. */
    public function storeBot(Request $request): JsonResponse
    {
        $this->authorizeOperator($request);
        $data = $request->validate([
            'organization_id' => ['nullable', 'integer', 'exists:organizations,id'],
            'username' => ['required', 'string', 'regex:/^[A-Za-z][A-Za-z0-9_]{3,30}[Bb][Oo][Tt]$/'],
            'token' => ['required', 'string', 'regex:/^\d{5,}:[A-Za-z0-9_-]{30,}$/'],
        ], [
            'username.regex' => 'Enter the bot username without @; it ends in "bot".',
            'token.regex' => 'This does not look like a bot token from BotFather.',
        ]);

        $scopeTaken = TelegramBot::where('is_active', true)->where('organization_id', $data['organization_id'] ?? null)->exists();
        if ($scopeTaken) {
            throw new DomainException('bot.exists', isset($data['organization_id'])
                ? 'This business already has an active bot. Switch it off first.'
                : 'There is already an active shared bot. Switch it off first.');
        }

        $bot = TelegramBot::create([
            'organization_id' => $data['organization_id'] ?? null,
            'username' => $data['username'],
            'token' => $data['token'],
            'webhook_secret' => Str::random(48),
        ]);

        return response()->json(['bot' => $this->presentBot($bot)], 201);
    }

    public function updateBot(Request $request, string $botPublicId): JsonResponse
    {
        $this->authorizeOperator($request);
        $bot = $this->bot($botPublicId);
        $data = $request->validate(['is_active' => ['required', 'boolean']]);

        if ($data['is_active'] && ! $bot->is_active
            && TelegramBot::where('is_active', true)->where('organization_id', $bot->organization_id)->exists()) {
            throw new DomainException('bot.exists', 'Another bot is already active for the same scope. Switch that one off first.');
        }
        $bot->update(['is_active' => $data['is_active']]);

        return response()->json(['bot' => $this->presentBot($bot)]);
    }

    /** Tell Telegram where to deliver this bot's updates, with a fresh secret. */
    public function connectBot(Request $request, string $botPublicId, TelegramClient $telegram): JsonResponse
    {
        $this->authorizeOperator($request);
        $bot = $this->bot($botPublicId);
        $previousSecret = $bot->webhook_secret;
        $bot->update(['webhook_secret' => Str::random(48)]);

        try {
            $telegram->setWebhook($bot, $this->webhookUrl($bot));
        } catch (RuntimeException $e) {
            $bot->update(['webhook_secret' => $previousSecret]); // Telegram still holds the old one
            throw new DomainException('bot.connect_failed', 'Telegram did not accept the connection: '.$e->getMessage(), 502);
        }

        return response()->json(['bot' => $this->presentBot($bot), 'connected' => true]);
    }

    /** Not found rather than forbidden: the panel's existence is not advertised to ordinary accounts. */
    private function authorizeOperator(Request $request): void
    {
        if (! $request->user()->is_platform_admin) {
            throw new DomainException('not_found', 'Not found.', 404);
        }
    }

    private function organization(int $id): Organization
    {
        return Organization::find($id) ?? throw new DomainException('organization.not_found', 'Business not found.', 404);
    }

    private function bot(string $publicId): TelegramBot
    {
        return TelegramBot::where('public_id', $publicId)->first() ?? throw new DomainException('bot.not_found', 'Bot not found.', 404);
    }

    private function webhookUrl(TelegramBot $bot): string
    {
        return url("/api/webhooks/telegram/{$bot->public_id}");
    }

    /** @return array<string, mixed> */
    private function presentOrganization(Organization $org): array
    {
        return ['id' => $org->id, 'created_at' => $org->created_at?->toIso8601String()]
            + $org->only(['name', 'slug', 'timezone', 'default_locale', 'currency', 'platform_fee_bps'])
            + [
                'subscription' => $this->subscriptions->summary($org),
                'subscription_paid_minor' => (int) SubscriptionPayment::where('organization_id', $org->id)->sum('amount_minor'),
            ];
    }

    /**
     * The token and the webhook secret are never part of this.
     *
     * @return array<string, mixed>
     */
    private function presentBot(TelegramBot $bot): array
    {
        return [
            'public_id' => $bot->public_id,
            'username' => $bot->username,
            'organization_id' => $bot->organization_id,
            'organization' => $bot->organization?->name,
            'is_active' => (bool) ($bot->is_active ?? true),
            'webhook_url' => $this->webhookUrl($bot),
        ];
    }
}
