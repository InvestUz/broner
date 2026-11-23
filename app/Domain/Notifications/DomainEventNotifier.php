<?php

namespace App\Domain\Notifications;

use App\Domain\Booking\Events\BookingApprovalRequested;
use App\Domain\Booking\Events\BookingCancelled;
use App\Domain\Booking\Events\BookingCompleted;
use App\Domain\Booking\Events\BookingConfirmed;
use App\Domain\Booking\Events\BookingCreated;
use App\Domain\Booking\Models\Booking;
use App\Domain\Payments\Events\PaymentFailed;
use App\Domain\Payments\Events\PaymentSucceeded;
use App\Domain\Shared\Money;
use App\Domain\Tenancy\Models\Membership;
use Illuminate\Events\Dispatcher;

/** Maps domain events to notifications. The domain services know nothing about who gets told. */
class DomainEventNotifier
{
    public function __construct(private readonly NotificationDispatcher $dispatcher) {}

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(BookingCreated::class, fn (BookingCreated $e) => $this->booking($e->booking, NotificationEvent::BookingCreated, staff: true));
        $events->listen(BookingConfirmed::class, fn (BookingConfirmed $e) => $this->booking($e->booking, NotificationEvent::BookingConfirmed));
        $events->listen(BookingCancelled::class, fn (BookingCancelled $e) => $this->booking($e->booking, NotificationEvent::BookingCancelled, staff: true));
        $events->listen(BookingApprovalRequested::class, fn (BookingApprovalRequested $e) => $this->approvalRequested($e->booking));
        $events->listen(BookingCompleted::class, fn (BookingCompleted $e) => $this->completed($e->booking));
        $events->listen(PaymentSucceeded::class, fn (PaymentSucceeded $e) => $this->payment($e, NotificationEvent::PaymentSucceeded));
        $events->listen(PaymentFailed::class, fn (PaymentFailed $e) => $this->payment($e, NotificationEvent::PaymentFailed));
    }

    public function booking(Booking $booking, NotificationEvent $event, bool $staff = false): void
    {
        $org = $booking->organization;
        $data = $this->bookingData($booking);
        $this->dispatcher->notify($org, $event, $booking->customer, ['link' => route('booking', $booking->reference)] + $data, "booking:{$booking->id}");

        if ($staff) {
            // Owners and whoever manages that branch. Cancellations by the customer matter to them too.
            foreach (Membership::managersOf($org->id, $booking->branch_id) as $manager) {
                $this->dispatcher->notify($org, $event, $manager->user, $data, "booking:{$booking->id}");
            }
        }
    }

    /** Managers get the request with approve / reject buttons in Telegram; the bot handles the taps. */
    private function approvalRequested(Booking $booking): void
    {
        $keyboard = [[
            ['text' => '✅', 'callback_data' => "ap:{$booking->id}"],
            ['text' => '❌', 'callback_data' => "rj:{$booking->id}"],
        ]];
        foreach (Membership::managersOf($booking->organization_id, $booking->branch_id) as $manager) {
            $this->dispatcher->notify($booking->organization, NotificationEvent::BookingApprovalRequested, $manager->user, $this->bookingData($booking), "booking:{$booking->id}", $keyboard);
        }
    }

    /** The customer is thanked and asked for a rating, with 1–5 buttons in Telegram. */
    private function completed(Booking $booking): void
    {
        $stars = array_map(fn (int $n) => ['text' => "$n ★", 'callback_data' => "fb:{$booking->id}:$n"], [1, 2, 3, 4, 5]);
        $this->dispatcher->notify($booking->organization, NotificationEvent::BookingCompleted, $booking->customer, $this->bookingData($booking), "booking:{$booking->id}", [$stars]);
    }

    private function payment(PaymentSucceeded|PaymentFailed $e, NotificationEvent $event): void
    {
        $payment = $e->payment;
        if ($payment->customer_id === null) {
            return;
        }
        $this->dispatcher->notify($payment->organization, $event, $payment->booking->customer, [
            'amount' => Money::format($payment->amount_minor, $payment->currency),
            'service' => $payment->booking->service->name,
            'reference' => substr($payment->reference, 0, 8),
        ], "payment:{$payment->id}");
    }

    /** @return array<string, string> */
    private function bookingData(Booking $booking): array
    {
        return [
            'service' => $booking->service->name,
            'time' => $booking->starts_at->setTimezone($booking->organization->timezone)->format('d.m.Y H:i'),
            'customer' => $booking->customer->name,
            'branch' => $booking->branch->name,
            'total' => Money::format($booking->total_minor, $booking->currency),
            // Staff get their workspace; the customer's own link replaces this where they are the recipient.
            'link' => route('staff.workspace', $booking->organization->slug),
        ];
    }
}
