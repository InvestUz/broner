<?php

namespace App\Http\Controllers\Api;

use App\Domain\Booking\BookingStatus;
use App\Domain\Booking\Models\Booking;
use App\Domain\Payments\Models\Payment;
use App\Domain\Payments\Models\Refund;
use App\Domain\Payments\PaymentMethod;
use App\Domain\Payments\PaymentService;
use App\Domain\Payments\ReconciliationService;
use App\Domain\Reporting\ReportService;
use App\Domain\Shared\DomainException;
use App\Domain\Telegram\Models\TelegramBot;
use App\Domain\Telegram\TelegramLinkService;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\Models\Organization;
use App\Domain\Tenancy\Role;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Authenticated staff operations. Every action first resolves the caller's
 * membership in the organization named in the URL; records are then loaded
 * through that organization, so an id from another tenant is simply not found.
 */
class StaffApiController
{
    public function recordOfflinePayment(Request $request, string $orgSlug, string $bookingReference, PaymentService $payments): JsonResponse
    {
        $membership = $this->membership($request, $orgSlug);
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1'],
            'method' => ['required', Rule::in(['cash', 'card_terminal', 'bank_transfer'])],
        ]);
        $booking = Booking::where('organization_id', $membership->organization_id)->where('reference', $bookingReference)->first()
            ?? throw new DomainException('booking.not_found', 'Booking not found.', 404);

        $payment = $payments->recordOffline($booking, $data['amount_minor'], PaymentMethod::from($data['method']), $request->user());

        return response()->json(['payment' => $payment->toPublicArray()], 201);
    }

    public function refund(Request $request, string $orgSlug, string $paymentReference, PaymentService $payments): JsonResponse
    {
        $membership = $this->membership($request, $orgSlug, [Role::Owner, Role::Manager]);
        $data = $request->validate(['amount_minor' => ['required', 'integer', 'min:1'], 'reason' => ['nullable', 'string', 'max:191']]);

        $refund = $payments->refund($this->payment($membership, $paymentReference), $data['amount_minor'], $request->user(), $data['reason'] ?? null);

        return response()->json(['refund' => $refund->only(['reference', 'amount_minor', 'status', 'reason'])], 201);
    }

    public function reconcile(Request $request, string $orgSlug, string $paymentReference, ReconciliationService $reconciliation): JsonResponse
    {
        $membership = $this->membership($request, $orgSlug, [Role::Owner, Role::Manager]);
        $payment = $this->payment($membership, $paymentReference);

        return response()->json(['result' => $reconciliation->reconcilePayment($payment), 'payment' => $payment->refresh()->toPublicArray()]);
    }

    public function channelReport(Request $request, string $orgSlug, ReportService $reports): JsonResponse
    {
        $membership = $this->membership($request, $orgSlug, [Role::Owner, Role::Manager]);
        [$from, $to] = $this->period($request);

        return response()->json(['channels' => $reports->channels($membership->organization, $from, $to)]);
    }

    public function branchPaymentReport(Request $request, string $orgSlug, ReportService $reports): JsonResponse
    {
        $membership = $this->membership($request, $orgSlug, [Role::Owner, Role::Manager]);
        [$from, $to] = $this->period($request);

        // A manager bound to a branch sees that branch only.
        return response()->json(['rows' => $reports->branchPayments($membership->organization, $from, $to, $membership->branch_id)]);
    }

    /**
     * Cancelled bookings the business is still holding money for, payment by
     * payment, so a manager can give it back. A manager bound to a branch sees that branch only.
     */
    public function refundsDue(Request $request, string $orgSlug): JsonResponse
    {
        $membership = $this->membership($request, $orgSlug, [Role::Owner, Role::Manager]);

        $rows = Payment::with(['booking.customer', 'booking.service'])
            ->where('payments.organization_id', $membership->organization_id)
            ->whereNotNull('succeeded_at')->whereColumn('refunded_minor', '<', 'amount_minor')
            ->whereHas('booking', fn ($q) => $q->where('status', BookingStatus::Cancelled))
            ->when($membership->role === Role::Manager && $membership->branch_id, fn ($q) => $q->where('branch_id', $membership->branch_id))
            ->orderBy('id')->get()
            ->map(function (Payment $payment) {
                $requested = (int) Refund::where('payment_id', $payment->id)->where('status', 'manual_required')->sum('amount_minor');

                return [
                    'payment_reference' => $payment->reference,
                    'method' => $payment->method->value,
                    'branch_id' => $payment->branch_id,
                    'refundable_minor' => $payment->amount_minor - $payment->refunded_minor,
                    // Asked for but not yet confirmed by the provider: staff return it in the provider's dashboard.
                    'awaiting_provider_minor' => $requested,
                    'currency' => $payment->currency,
                    'booking' => [
                        'reference' => $payment->booking->reference,
                        'service' => $payment->booking->service->name,
                        'starts_at' => $payment->booking->starts_at->toIso8601String(),
                        'cancelled_at' => $payment->booking->cancelled_at?->toIso8601String(),
                        'customer' => ['name' => $payment->booking->customer->name, 'phone' => $payment->booking->customer->phone],
                    ],
                ];
            });

        return response()->json(['rows' => $rows]);
    }

    /** The signed-in staff member asks for a one-time code to link their own Telegram account. */
    public function issueTelegramLinkToken(Request $request, string $orgSlug, TelegramLinkService $links): JsonResponse
    {
        $membership = $this->membership($request, $orgSlug);
        $token = $links->issueToken($membership);
        $bot = TelegramBot::forOrganization($membership->organization_id);

        return response()->json([
            'token' => $token,
            'expires_in_seconds' => TelegramLinkService::TOKEN_TTL_MINUTES * 60,
            'deep_link' => $bot ? "https://t.me/{$bot->username}?start=link_{$token}" : null,
        ], 201);
    }

    public function revokeTelegramLink(Request $request, string $orgSlug, TelegramLinkService $links): JsonResponse
    {
        return response()->json(['revoked' => $links->revoke($this->membership($request, $orgSlug))]);
    }

    /** @param list<Role>|null $roles */
    private function membership(Request $request, string $orgSlug, ?array $roles = null): Membership
    {
        $org = Organization::where('slug', $orgSlug)->first();
        $membership = $org ? Membership::where('organization_id', $org->id)->where('user_id', $request->user()->id)->where('is_active', true)->first() : null;

        // Same answer whether the organization is missing or the caller is not in it.
        if (! $membership || ($roles !== null && ! in_array($membership->role, $roles, true))) {
            throw new DomainException('auth.forbidden', 'You do not have access to this organization.', 403);
        }

        return $membership;
    }

    private function payment(Membership $membership, string $reference): Payment
    {
        return Payment::where('organization_id', $membership->organization_id)->where('reference', $reference)->first()
            ?? throw new DomainException('payment.not_found', 'Payment not found.', 404);
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    private function period(Request $request): array
    {
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from']]);

        return [
            isset($data['from']) ? CarbonImmutable::parse($data['from']) : CarbonImmutable::now()->subDays(30),
            isset($data['to']) ? CarbonImmutable::parse($data['to']) : CarbonImmutable::now(),
        ];
    }
}
