<?php

namespace App\Http\Controllers\Api;

use App\Domain\Booking\BookingService;
use App\Domain\Booking\BookingStatus;
use App\Domain\Booking\Models\Booking;
use App\Domain\Booking\Models\Feedback;
use App\Domain\Booking\Models\Service;
use App\Domain\Payments\Models\Payment;
use App\Domain\Payments\PaymentPurpose;
use App\Domain\Payments\PaymentService;
use App\Domain\Shared\Channel;
use App\Domain\Shared\DomainException;
use App\Domain\Tenancy\Models\Branch;
use App\Domain\Tenancy\Models\Customer;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\Models\Organization;
use App\Domain\Tenancy\Role;
use App\Domain\Tenancy\SubscriptionService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Customer-facing booking API. The public website and the Telegram Mini App
 * hit the same actions; the only differences are how the customer is
 * identified and which channel is recorded.
 */
class BookingApiController
{
    public function __construct(
        private readonly BookingService $bookings,
        private readonly PaymentService $payments,
        private readonly SubscriptionService $subscriptions,
    ) {}

    public function catalog(string $orgSlug): JsonResponse
    {
        $org = $this->organization($orgSlug);

        return response()->json([
            'organization' => ['name' => $org->name, 'slug' => $org->slug, 'timezone' => $org->timezone, 'currency' => $org->currency],
            // False when the business has not paid for the platform: the page says so instead of offering times.
            'accepting_bookings' => ! $this->subscriptions->isSuspended($org),
            'online_payments' => (bool) config('payments.customer_payments'),
            'branches' => Branch::where('organization_id', $org->id)->where('is_active', true)->get(['id', 'name', 'address', 'opens_at', 'closes_at']),
            'services' => Service::where('organization_id', $org->id)->where('is_active', true)->get(['id', 'name', 'duration_minutes', 'price_minor', 'deposit_minor'])
                ->map(fn (Service $s) => ['deposit_minor' => config('payments.customer_payments') ? $s->deposit_minor : 0] + $s->toArray()),
            'employees' => Membership::with('user:id,name')->where('organization_id', $org->id)->where('is_active', true)->where('role', Role::Employee)->get()
                ->map(fn (Membership $m) => ['id' => $m->id, 'name' => $m->user->name, 'branch_id' => $m->branch_id]),
        ]);
    }

    public function slots(Request $request, string $orgSlug): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['required', 'integer'],
            'service_id' => ['required', 'integer'],
            'employee_id' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);
        $slots = $this->bookings->availableSlots($this->organization($orgSlug), $data['branch_id'], $data['service_id'], $data['employee_id'], $data['date']);

        return response()->json(['slots' => array_map(fn (CarbonImmutable $s) => $s->toIso8601String(), $slots)]);
    }

    public function store(Request $request, string $orgSlug): JsonResponse
    {
        $org = $this->organization($orgSlug);
        $telegramUser = $request->attributes->get('telegram_user');

        $data = $request->validate([
            'branch_id' => ['required', 'integer'],
            'service_id' => ['required', 'integer'],
            'employee_id' => ['required', 'integer'],
            'starts_at' => ['required', 'date'],
            'name' => [Rule::requiredIf(! $telegramUser), 'string', 'max:120'],
            'phone' => [Rule::requiredIf(! $telegramUser), 'string', 'regex:/^\+?[0-9]{9,15}$/'],
            'email' => ['nullable', 'email', 'max:255'],
        ]);

        if ($telegramUser) {
            // Identity comes from verified initData, never from the request body.
            $customer = Customer::firstOrCreate(
                ['organization_id' => $org->id, 'telegram_user_id' => $telegramUser['id']],
                ['name' => trim(($telegramUser['first_name'] ?? '').' '.($telegramUser['last_name'] ?? '')) ?: 'Telegram user', 'telegram_bot_id' => $request->attributes->get('telegram_bot')->id],
            );
            $channel = Channel::TelegramMiniApp;
        } else {
            $customer = Customer::firstOrCreate(['organization_id' => $org->id, 'phone' => $data['phone']], ['name' => $data['name']]);
            // An address is only ever added, never replaced: the phone number is not verified, so a
            // stranger who knows it must not be able to redirect that customer's messages to themselves.
            if (filled($data['email'] ?? null) && $customer->email === null) {
                $customer->update(['email' => $data['email']]);
            }
            $channel = Channel::Web;
        }

        $booking = $this->bookings->create($org, $customer, $data['branch_id'], $data['service_id'], $data['employee_id'], CarbonImmutable::parse($data['starts_at']), $channel);

        return response()->json(['booking' => $this->present($booking)], 201);
    }

    public function show(string $reference): JsonResponse
    {
        return response()->json(['booking' => $this->present($this->booking($reference))]);
    }

    public function cancel(string $reference): JsonResponse
    {
        return response()->json(['booking' => $this->present($this->bookings->cancel($this->booking($reference)))]);
    }

    /** The customer moves their own upcoming booking to another time the business offers. */
    public function reschedule(Request $request, string $reference): JsonResponse
    {
        $data = $request->validate(['starts_at' => ['required', 'date']]);
        $booking = $this->booking($reference);
        if ($booking->starts_at->isPast()) {
            throw new DomainException('booking.not_reschedulable', 'This booking can no longer be rescheduled.');
        }

        return response()->json(['booking' => $this->present($this->bookings->reschedule($booking, CarbonImmutable::parse($data['starts_at'])))]);
    }

    /** Start (or resume) checkout. Returns a provider-hosted URL; card data never touches this application. */
    public function pay(Request $request, string $reference): JsonResponse
    {
        $data = $request->validate([
            'purpose' => ['required', Rule::enum(PaymentPurpose::class)],
            'amount_minor' => ['required_if:purpose,partial', 'integer', 'min:1'],
            'return_url' => ['nullable', 'url', 'max:255'],
        ]);
        $booking = $this->booking($reference);
        $telegramUser = $request->attributes->get('telegram_user');
        if ($telegramUser && (int) $booking->customer->telegram_user_id !== $telegramUser['id']) {
            throw new DomainException('booking.not_found', 'Booking not found.', 404); // someone else's booking
        }
        $channel = $telegramUser ? Channel::TelegramMiniApp : Channel::Web;

        $payment = $this->payments->initiateForBooking($booking, PaymentPurpose::from($data['purpose']), $channel, $data['return_url'] ?? null, $data['amount_minor'] ?? null);

        return response()->json(['payment' => $payment->toPublicArray()], 201);
    }

    /**
     * Read-only. The page a customer lands on after checkout polls this; the
     * redirect itself carries no authority and changes nothing.
     */
    public function paymentStatus(string $reference): JsonResponse
    {
        $payment = Payment::where('reference', $reference)->first() ?? throw new DomainException('payment.not_found', 'Payment not found.', 404);

        return response()->json(['payment' => $payment->toPublicArray(), 'booking' => $payment->booking ? $this->present($payment->booking) : null]);
    }

    public function feedback(Request $request, string $reference): JsonResponse
    {
        $data = $request->validate(['rating' => ['required', 'integer', 'between:1,5'], 'comment' => ['nullable', 'string', 'max:2000']]);
        $feedback = $this->bookings->leaveFeedback($this->booking($reference), $data['rating'], Channel::Web, $data['comment'] ?? null);

        return response()->json(['feedback' => $feedback->only(['rating', 'comment'])], 201);
    }

    private function organization(string $slug): Organization
    {
        return Organization::where('slug', $slug)->first() ?? throw new DomainException('organization.not_found', 'Business not found.', 404);
    }

    private function booking(string $reference): Booking
    {
        return Booking::where('reference', $reference)->first() ?? throw new DomainException('booking.not_found', 'Booking not found.', 404);
    }

    /** @return array<string, mixed> */
    private function present(Booking $booking): array
    {
        $booking->refresh();

        return [
            'reference' => $booking->reference,
            'status' => $booking->status->value,
            'payment_status' => $booking->payment_status->value,
            'channel' => $booking->channel->value,
            'starts_at' => $booking->starts_at->toIso8601String(),
            'ends_at' => $booking->ends_at->toIso8601String(),
            'total_minor' => $booking->total_minor,
            'deposit_minor' => $booking->deposit_minor,
            'paid_minor' => $booking->paid_minor,
            'refunded_minor' => $booking->refunded_minor,
            'outstanding_minor' => $booking->outstandingMinor(),
            'currency' => $booking->currency,
            'awaiting_approval' => $booking->requires_approval && $booking->status === BookingStatus::Pending,
            'pay_by' => $booking->status === BookingStatus::Pending && ! $booking->requires_approval && (int) $booking->paid_minor === 0
                ? $booking->created_at->copy()->addMinutes((int) config('booking.unpaid_hold_minutes'))->toIso8601String() : null,
            'online_payments' => (bool) config('payments.customer_payments'),
            'feedback_left' => Feedback::where('booking_id', $booking->id)->exists(),
            'organization' => ['name' => $booking->organization->name, 'slug' => $booking->organization->slug, 'timezone' => $booking->organization->timezone],
            'branch' => ['name' => $booking->branch->name, 'address' => $booking->branch->address],
            'service' => $booking->service->name,
            'employee' => $booking->employee?->user->name,
            // What the page needs to ask for free times when the customer moves the booking.
            'slot_query' => ['branch_id' => $booking->branch_id, 'service_id' => $booking->service_id, 'employee_id' => $booking->employee_membership_id],
        ];
    }
}
