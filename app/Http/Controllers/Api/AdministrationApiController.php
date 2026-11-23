<?php

namespace App\Http\Controllers\Api;

use App\Domain\Booking\Models\Service;
use App\Domain\Notifications\Channels\LogSmsSender;
use App\Domain\Notifications\Channels\SmsSender;
use App\Domain\Notifications\Models\NotificationSetting;
use App\Domain\Notifications\NotificationChannel;
use App\Domain\Notifications\NotificationEvent;
use App\Domain\Payments\Models\PaymentProviderAccount;
use App\Domain\Shared\DomainException;
use App\Domain\Telegram\TelegramLinkService;
use App\Domain\Tenancy\IndustryTemplates;
use App\Domain\Tenancy\Models\Branch;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\Models\Organization;
use App\Domain\Tenancy\Models\SubscriptionPayment;
use App\Domain\Tenancy\Role;
use App\Domain\Tenancy\StaffService;
use App\Domain\Tenancy\SubscriptionCheckout;
use App\Domain\Tenancy\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Organization administration: places, services, staff, payment provider
 * accounts and notification switches. Owners only. Every record is loaded
 * through the caller's organization, so an id from another tenant is not found.
 */
class AdministrationApiController
{
    /** Everything the administration screen shows, in one read. */
    public function show(Request $request, string $orgSlug, SubscriptionService $subscriptions, SubscriptionCheckout $checkout): JsonResponse
    {
        $org = $this->organizationOwnedBy($request, $orgSlug);
        // Coming back from checkout proves nothing, so ask the provider about any invoice still open.
        $checkout->reconcile($org);
        $org->refresh();
        $settings = NotificationSetting::where('organization_id', $org->id)->get();

        return response()->json([
            'customer_payments' => (bool) config('payments.customer_payments'),
            'industries' => app(IndustryTemplates::class)->catalogue(app()->getLocale(), $org->default_locale),
            // The ways a message can actually reach someone today. SMS needs a provider; the website has no inbox yet.
            'notification_channels' => array_values(array_filter(['telegram', 'email', app(SmsSender::class) instanceof LogSmsSender ? null : 'sms'])),
            'subscription' => $subscriptions->summary($org) + [
                'online_payment_available' => $checkout->available(),
                'payments' => SubscriptionPayment::where('organization_id', $org->id)->latest('id')->limit(12)->get()
                    ->map(fn (SubscriptionPayment $p) => ['amount_minor' => $p->amount_minor, 'months' => $p->months, 'method' => $p->method,
                        'period_from' => $p->period_from->format('Y-m-d'), 'period_to' => $p->period_to->format('Y-m-d'), 'paid_on' => $p->created_at->format('Y-m-d')]),
            ],
            'organization' => $this->presentOrganization($org),
            'branches' => Branch::where('organization_id', $org->id)->orderBy('id')->get()->map(fn (Branch $b) => $this->presentBranch($b)),
            'services' => Service::where('organization_id', $org->id)->orderBy('id')->get()->map(fn (Service $s) => $this->presentService($s)),
            'staff' => Membership::with('user')->where('organization_id', $org->id)->orderBy('id')->get()->map(fn (Membership $m) => $this->presentStaff($m)),
            'payment_accounts' => PaymentProviderAccount::where('organization_id', $org->id)->orderBy('id')->get()->map(fn (PaymentProviderAccount $a) => $this->presentAccount($a)),
            'notifications' => collect(NotificationEvent::cases())->map(fn (NotificationEvent $event) => [
                'event' => $event->value,
                'channels' => collect(NotificationChannel::cases())->mapWithKeys(fn (NotificationChannel $channel) => [
                    $channel->value => (bool) ($settings->first(fn (NotificationSetting $s) => $s->event === $event->value && $s->channel === $channel->value)?->enabled
                        ?? $channel->enabledByDefault()),
                ]),
            ]),
        ]);
    }

    /** Fill in a first place and the usual services for a kind of business. Adds only what is missing. */
    public function applyTemplate(Request $request, string $orgSlug, IndustryTemplates $templates): JsonResponse
    {
        $org = $this->organizationOwnedBy($request, $orgSlug);
        $data = $request->validate(['industry' => ['required', Rule::in($templates->keys())]]);

        return response()->json($templates->apply($org, $data['industry']));
    }

    /** The owner starts paying the subscription online. Answers with the provider's checkout address. */
    public function subscriptionCheckout(Request $request, string $orgSlug, SubscriptionCheckout $checkout): JsonResponse
    {
        $org = $this->organizationOwnedBy($request, $orgSlug);
        $data = $request->validate([
            'months' => ['required', 'integer', Rule::in([1, 3, 6, 12])],
            'return_url' => ['nullable', 'url', 'max:255'],
        ]);

        $invoice = $checkout->start($org, $data['months'], $request->user(), $data['return_url'] ?? null);

        return response()->json(['invoice' => [
            'reference' => $invoice->reference,
            'amount_minor' => $invoice->amount_minor,
            'currency' => $invoice->currency,
            'months' => $invoice->months,
            'payment_url' => $invoice->payment_url,
        ]], 201);
    }

    public function updateOrganization(Request $request, string $orgSlug): JsonResponse
    {
        $org = $this->organizationOwnedBy($request, $orgSlug);
        $org->update($request->validate([
            'name' => ['required', 'string', 'max:120'],
            'timezone' => ['required', 'timezone:all'],
            'default_locale' => ['required', Rule::in(['uz', 'ru', 'en'])],
            'require_booking_approval' => ['required', 'boolean'],
        ]));

        return response()->json(['organization' => $this->presentOrganization($org)]);
    }

    public function storeBranch(Request $request, string $orgSlug): JsonResponse
    {
        $org = $this->organizationOwnedBy($request, $orgSlug);
        $branch = Branch::create(['organization_id' => $org->id] + $this->validatedBranch($request));

        return response()->json(['branch' => $this->presentBranch($branch)], 201);
    }

    public function updateBranch(Request $request, string $orgSlug, int $branchId): JsonResponse
    {
        $org = $this->organizationOwnedBy($request, $orgSlug);
        $branch = Branch::where('organization_id', $org->id)->find($branchId) ?? throw new DomainException('branch.not_found', 'Place not found.', 404);
        $branch->update($this->validatedBranch($request));

        return response()->json(['branch' => $this->presentBranch($branch)]);
    }

    public function storeService(Request $request, string $orgSlug): JsonResponse
    {
        $org = $this->organizationOwnedBy($request, $orgSlug);
        $service = Service::create(['organization_id' => $org->id] + $this->validatedService($request));

        return response()->json(['service' => $this->presentService($service)], 201);
    }

    public function updateService(Request $request, string $orgSlug, int $serviceId): JsonResponse
    {
        $org = $this->organizationOwnedBy($request, $orgSlug);
        $service = Service::where('organization_id', $org->id)->find($serviceId) ?? throw new DomainException('service.not_found', 'Service not found.', 404);
        $service->update($this->validatedService($request));

        return response()->json(['service' => $this->presentService($service)]);
    }

    public function storeStaff(Request $request, string $orgSlug, StaffService $staff): JsonResponse
    {
        $org = $this->organizationOwnedBy($request, $orgSlug);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255'],
        ] + $this->staffRules());

        $added = $staff->add($org, $data['name'], $data['email'], Role::from($data['role']), $data['branch_id'] ?? null, $data['commission_bps']);

        // The temporary password appears in this one response and is stored only as a hash.
        return response()->json(['staff' => $this->presentStaff($added['membership']), 'temporary_password' => $added['temporary_password']], 201);
    }

    public function updateStaff(Request $request, string $orgSlug, int $membershipId, StaffService $staff, TelegramLinkService $links): JsonResponse
    {
        $org = $this->organizationOwnedBy($request, $orgSlug);
        $membership = Membership::where('organization_id', $org->id)->find($membershipId) ?? throw new DomainException('membership.not_found', 'Staff member not found.', 404);
        $data = $request->validate($this->staffRules() + ['is_active' => ['required', 'boolean']]);

        $membership = $staff->update($membership, Role::from($data['role']), $data['branch_id'] ?? null, $data['commission_bps'], $data['is_active']);
        if (! $membership->is_active) {
            $links->revoke($membership); // someone who no longer works here loses the bot too
        }

        return response()->json(['staff' => $this->presentStaff($membership)]);
    }

    /** A staff member forgot their password: issue a new temporary one, shown to the owner once. */
    public function resetStaffPassword(Request $request, string $orgSlug, int $membershipId, StaffService $staff): JsonResponse
    {
        $org = $this->organizationOwnedBy($request, $orgSlug);
        $membership = Membership::with('user')->where('organization_id', $org->id)->find($membershipId) ?? throw new DomainException('membership.not_found', 'Staff member not found.', 404);

        return response()->json(['staff' => $this->presentStaff($membership), 'temporary_password' => $staff->issueNewPassword($membership)]);
    }

    /** Connect a TEZCHECK account. Secrets are accepted here and never sent back. */
    public function storePaymentAccount(Request $request, string $orgSlug): JsonResponse
    {
        $org = $this->organizationOwnedBy($request, $orgSlug);
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('organization_id', $org->id)],
            'mode' => ['required', Rule::in(['live', 'test'])],
            'api_key' => ['required', 'string', 'min:8', 'max:255'],
            'webhook_secret' => ['required', 'string', 'min:8', 'max:255'],
            'cash_desk_code' => ['nullable', 'string', 'max:64'],
            'sign_requests' => ['required', 'boolean'],
        ]);

        $taken = PaymentProviderAccount::where('organization_id', $org->id)->where('provider', 'tezcheck')->where('is_active', true)
            ->where('branch_id', $data['branch_id'] ?? null)->exists();
        if ($taken) {
            throw new DomainException('payment_account.exists', 'An active account is already connected here. Switch it off before connecting another.');
        }

        $account = PaymentProviderAccount::create([
            'organization_id' => $org->id,
            'branch_id' => $data['branch_id'] ?? null,
            'provider' => 'tezcheck',
            'mode' => $data['mode'],
            'credentials' => ['api_key' => $data['api_key'], 'webhook_secrets' => [$data['webhook_secret']]],
            'cash_desk_code' => $data['cash_desk_code'] ?? null,
            'sign_requests' => $data['sign_requests'],
        ]);

        return response()->json(['payment_account' => $this->presentAccount($account)], 201);
    }

    /**
     * Switch an account on or off, or rotate its secrets. A new webhook secret
     * is added in front of the current one, so deliveries signed with either
     * verify while the provider's dashboard is being updated.
     */
    public function updatePaymentAccount(Request $request, string $orgSlug, string $accountPublicId): JsonResponse
    {
        $org = $this->organizationOwnedBy($request, $orgSlug);
        $account = PaymentProviderAccount::where('organization_id', $org->id)->where('public_id', $accountPublicId)->first()
            ?? throw new DomainException('payment_account.not_found', 'Payment account not found.', 404);
        $data = $request->validate([
            'is_active' => ['required', 'boolean'],
            'api_key' => ['nullable', 'string', 'min:8', 'max:255'],
            'webhook_secret' => ['nullable', 'string', 'min:8', 'max:255'],
        ]);

        $credentials = $account->credentials;
        if (filled($data['api_key'] ?? null)) {
            $credentials['api_key'] = $data['api_key'];
        }
        if (filled($data['webhook_secret'] ?? null)) {
            $credentials['webhook_secrets'] = array_slice(array_values(array_unique([$data['webhook_secret'], ...($credentials['webhook_secrets'] ?? [])])), 0, 2);
        }
        $account->update(['is_active' => $data['is_active'], 'credentials' => $credentials]);

        return response()->json(['payment_account' => $this->presentAccount($account)]);
    }

    public function updateNotification(Request $request, string $orgSlug): JsonResponse
    {
        $org = $this->organizationOwnedBy($request, $orgSlug);
        $data = $request->validate([
            'event' => ['required', Rule::enum(NotificationEvent::class)],
            'channel' => ['required', Rule::enum(NotificationChannel::class)],
            'enabled' => ['required', 'boolean'],
        ]);

        NotificationSetting::updateOrCreate(
            ['organization_id' => $org->id, 'event' => $data['event'], 'channel' => $data['channel']],
            ['enabled' => $data['enabled']],
        );

        return response()->json(['event' => $data['event'], 'channel' => $data['channel'], 'enabled' => $data['enabled']]);
    }

    private function organizationOwnedBy(Request $request, string $orgSlug): Organization
    {
        $org = Organization::where('slug', $orgSlug)->first();
        $isOwner = $org && Membership::where('organization_id', $org->id)->where('user_id', $request->user()->id)
            ->where('is_active', true)->where('role', Role::Owner)->exists();

        // Same answer whether the organization is missing or the caller does not own it.
        if (! $isOwner) {
            throw new DomainException('auth.forbidden', 'You do not have access to this organization.', 403);
        }

        return $org;
    }

    /** @return array<string, mixed> */
    private function validatedBranch(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:255'],
            'opens_at' => ['required', 'date_format:H:i'],
            'closes_at' => ['required', 'date_format:H:i', 'after:opens_at'],
            'is_active' => ['required', 'boolean'],
        ], [
            'closes_at.after' => 'The closing time must be later than the opening time.',
        ]);
    }

    /** @return array<string, mixed> */
    private function validatedService(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'duration_minutes' => ['required', 'integer', 'between:5,720'],
            'price_minor' => ['required', 'integer', 'min:0'],
            'deposit_minor' => ['sometimes', 'integer', 'min:0', 'lte:price_minor'],
            'is_active' => ['required', 'boolean'],
        ], [
            'deposit_minor.lte' => 'The deposit cannot be more than the price.',
        ], [
            'duration_minutes' => 'length',
            'price_minor' => 'price',
            'deposit_minor' => 'deposit',
        ]);
    }

    /** @return array<string, list<mixed>> */
    private function staffRules(): array
    {
        return [
            'role' => ['required', Rule::enum(Role::class)],
            'branch_id' => ['nullable', 'integer'],
            'commission_bps' => ['required', 'integer', 'between:0,10000'],
        ];
    }

    /** @return array<string, mixed> */
    private function presentOrganization(Organization $org): array
    {
        return $org->only(['name', 'slug', 'timezone', 'default_locale', 'currency', 'require_booking_approval', 'industry']);
    }

    /** @return array<string, mixed> */
    private function presentBranch(Branch $branch): array
    {
        return $branch->only(['id', 'name', 'address', 'opens_at', 'closes_at', 'is_active']);
    }

    /** @return array<string, mixed> */
    private function presentService(Service $service): array
    {
        return ['is_active' => (bool) ($service->is_active ?? true)] + $service->only(['id', 'name', 'duration_minutes', 'price_minor', 'deposit_minor']);
    }

    /** @return array<string, mixed> */
    private function presentStaff(Membership $membership): array
    {
        return [
            'id' => $membership->id,
            'name' => $membership->user->name,
            'email' => $membership->user->email,
            'role' => $membership->role->value,
            'branch_id' => $membership->branch_id,
            'commission_bps' => $membership->commission_bps,
            'is_active' => $membership->is_active,
        ];
    }

    /**
     * What an owner may see of a provider account: where it applies and where
     * the provider must send webhooks. Never the credentials themselves.
     *
     * @return array<string, mixed>
     */
    private function presentAccount(PaymentProviderAccount $account): array
    {
        return [
            'public_id' => $account->public_id,
            'provider' => $account->provider,
            'branch_id' => $account->branch_id,
            'mode' => $account->mode ?? 'live',
            'cash_desk_code' => $account->cash_desk_code,
            'sign_requests' => (bool) $account->sign_requests,
            'is_active' => (bool) ($account->is_active ?? true),
            'webhook_url' => url("/api/webhooks/payments/{$account->provider}/{$account->public_id}"),
        ];
    }
}
