<?php

namespace App\Domain\Booking;

use App\Domain\Booking\Events\BookingApprovalRequested;
use App\Domain\Booking\Events\BookingCancelled;
use App\Domain\Booking\Events\BookingCompleted;
use App\Domain\Booking\Events\BookingConfirmed;
use App\Domain\Booking\Events\BookingCreated;
use App\Domain\Booking\Models\Booking;
use App\Domain\Booking\Models\Feedback;
use App\Domain\Booking\Models\Service;
use App\Domain\Shared\Channel;
use App\Domain\Shared\DomainException;
use App\Domain\Tenancy\Models\Branch;
use App\Domain\Tenancy\Models\Customer;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\Models\Organization;
use App\Domain\Tenancy\Role;
use App\Domain\Tenancy\SubscriptionService;
use App\Domain\Workforce\Models\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The single place bookings are created and changed. Web, Telegram bot and
 * Mini App all call this; none of them carries booking rules of its own.
 */
class BookingService
{
    public function __construct(private readonly SubscriptionService $subscriptions) {}

    /** @return list<CarbonImmutable> free slot start times (UTC) for one employee on one local date */
    public function availableSlots(Organization $org, int $branchId, int $serviceId, int $employeeMembershipId, string $localDate): array
    {
        [$branch, $service, $employee] = $this->resolve($org, $branchId, $serviceId, $employeeMembershipId);
        $grid = $this->bookableStarts($org, $branch, $service, $employee, $localDate);
        if ($grid === []) {
            return [];
        }

        $duration = $service->duration_minutes;
        $busy = $this->busyIntervals($employee->id, $grid[0], end($grid)->addMinutes($duration));
        $now = CarbonImmutable::now();
        $latest = $now->addDays((int) config('booking.max_days_ahead'));

        return array_values(array_filter($grid, function (CarbonImmutable $start) use ($busy, $duration, $now, $latest) {
            if ($start <= $now || $start > $latest) {
                return false;
            }
            foreach ($busy as [$busyStart, $busyEnd]) {
                if ($start < $busyEnd && $start->addMinutes($duration) > $busyStart) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * Every start time (UTC) the business offers for this service on a local
     * date, busy or not: back to back from opening time, ending by closing
     * time, and inside the employee's shifts when shifts are planned for that day.
     *
     * @return list<CarbonImmutable>
     */
    private function bookableStarts(Organization $org, Branch $branch, Service $service, Membership $employee, string $localDate): array
    {
        $open = CarbonImmutable::parse("$localDate {$branch->opens_at}", $org->timezone);
        $close = CarbonImmutable::parse("$localDate {$branch->closes_at}", $org->timezone);
        $day = CarbonImmutable::parse($localDate, $org->timezone);
        $shifts = Shift::where('membership_id', $employee->id)
            ->where('starts_at', '<', $day->endOfDay()->utc())->where('ends_at', '>', $day->startOfDay()->utc())
            ->get(['starts_at', 'ends_at']);

        $starts = [];
        for ($start = $open; $start->addMinutes($service->duration_minutes) <= $close; $start = $start->addMinutes($service->duration_minutes)) {
            $end = $start->addMinutes($service->duration_minutes);
            if ($shifts->isNotEmpty() && ! $shifts->contains(fn (Shift $shift) => $start >= $shift->starts_at && $end <= $shift->ends_at)) {
                continue;
            }
            $starts[] = $start->utc();
        }

        return $starts;
    }

    /** The time must be one the business actually offers, whatever the client sent. */
    private function assertOffered(Organization $org, Branch $branch, Service $service, Membership $employee, CarbonImmutable $startsAt): void
    {
        if ($startsAt > CarbonImmutable::now()->addDays((int) config('booking.max_days_ahead'))) {
            throw new DomainException('booking.too_far_ahead', 'This date is too far ahead to book yet.');
        }
        $localDate = $startsAt->setTimezone($org->timezone)->format('Y-m-d');
        foreach ($this->bookableStarts($org, $branch, $service, $employee, $localDate) as $offered) {
            if ($offered->equalTo($startsAt)) {
                return;
            }
        }

        throw new DomainException('booking.outside_hours', 'This time is not offered. Choose one of the free times shown.');
    }

    public function create(
        Organization $org,
        Customer $customer,
        int $branchId,
        int $serviceId,
        int $employeeMembershipId,
        CarbonImmutable $startsAt,
        Channel $channel,
        int $discountMinor = 0,
    ): Booking {
        if ($customer->organization_id !== $org->id) {
            throw new DomainException('customer.wrong_organization', 'Customer does not belong to this organization.');
        }
        if ($this->subscriptions->isSuspended($org)) {
            throw new DomainException('organization.suspended', 'This business is not taking new bookings right now.', 403);
        }
        [$branch, $service, $employee] = $this->resolve($org, $branchId, $serviceId, $employeeMembershipId);

        $startsAt = $startsAt->utc();
        $endsAt = $startsAt->addMinutes($service->duration_minutes);
        if ($startsAt <= CarbonImmutable::now()) {
            throw new DomainException('booking.in_past', 'The selected time has already passed.');
        }
        if ($discountMinor < 0 || $discountMinor > $service->price_minor) {
            throw new DomainException('booking.invalid_discount', 'Discount must be between zero and the service price.');
        }
        $this->assertOffered($org, $branch, $service, $employee, $startsAt);

        $booking = DB::transaction(function () use ($org, $customer, $branch, $service, $employee, $startsAt, $endsAt, $channel, $discountMinor) {
            // Serialize bookings per employee so two channels cannot take the same slot.
            Membership::whereKey($employee->id)->lockForUpdate()->first();
            $this->assertFree($employee->id, $startsAt, $endsAt);

            $total = $service->price_minor - $discountMinor;
            // With customer payments switched off for the platform, no booking asks for a prepayment.
            $deposit = config('payments.customer_payments') ? min($service->deposit_minor, $total) : 0;
            // No deposit normally means instant confirmation, unless the tenant wants a manager to decide.
            $needsApproval = $deposit === 0 && $org->require_booking_approval;
            $confirmed = $deposit === 0 && ! $needsApproval;

            return Booking::create([
                'requires_approval' => $needsApproval,
                'organization_id' => $org->id,
                'branch_id' => $branch->id,
                'customer_id' => $customer->id,
                'employee_membership_id' => $employee->id,
                'service_id' => $service->id,
                'channel' => $channel,
                'status' => $confirmed ? BookingStatus::Confirmed : BookingStatus::Pending,
                'confirmed_at' => $confirmed ? now() : null,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'price_minor' => $service->price_minor,
                'discount_minor' => $discountMinor,
                'total_minor' => $total,
                'deposit_minor' => $deposit,
                'currency' => $org->currency,
            ]);
        });

        BookingCreated::dispatch($booking);
        if ($booking->status === BookingStatus::Confirmed) {
            BookingConfirmed::dispatch($booking);
        } elseif ($booking->requires_approval) {
            BookingApprovalRequested::dispatch($booking);
        }

        return $booking;
    }

    /** A manager's decision on a booking that is waiting for approval. */
    public function decide(Booking $booking, Membership $actor, bool $approve): Booking
    {
        if ($actor->organization_id !== $booking->organization_id || ! $actor->canManageBranch($booking->branch_id)) {
            throw new DomainException('booking.forbidden', 'You cannot decide on this booking.', 403);
        }
        if (! $booking->requires_approval || $booking->status !== BookingStatus::Pending) {
            throw new DomainException('booking.not_awaiting_approval', 'This booking is not waiting for approval.');
        }

        $booking->update(['decided_by_membership_id' => $actor->id] + ($approve
            ? ['status' => BookingStatus::Confirmed, 'confirmed_at' => now()]
            : ['status' => BookingStatus::Cancelled, 'cancelled_at' => now()]));
        $approve ? BookingConfirmed::dispatch($booking) : BookingCancelled::dispatch($booking);

        return $booking;
    }

    /**
     * One local day of visits as the viewer may see them: an employee their
     * own, a manager their branch, an owner everything. Cancelled visits are left out.
     *
     * @return Collection<int, Booking>
     */
    public function appointmentsFor(Membership $viewer, CarbonImmutable $localDay): Collection
    {
        $dayStart = $localDay->startOfDay();

        return $this->visibleTo($viewer)
            ->whereBetween('starts_at', [$dayStart->utc(), $dayStart->endOfDay()->utc()])
            ->where('status', '!=', BookingStatus::Cancelled)
            ->orderBy('starts_at')->get();
    }

    /**
     * Upcoming bookings waiting for a decision the viewer is allowed to make.
     *
     * @return Collection<int, Booking>
     */
    public function awaitingApprovalFor(Membership $viewer): Collection
    {
        if (! in_array($viewer->role, [Role::Owner, Role::Manager], true)) {
            return new Collection;
        }

        return $this->visibleTo($viewer)
            ->where('requires_approval', true)->where('status', BookingStatus::Pending)
            ->where('starts_at', '>', now())
            ->orderBy('starts_at')->get();
    }

    /** @return Builder<Booking> */
    private function visibleTo(Membership $viewer): Builder
    {
        return Booking::with(['service', 'customer', 'employee.user'])->where('organization_id', $viewer->organization_id)
            ->when($viewer->role === Role::Employee, fn ($q) => $q->where('employee_membership_id', $viewer->id))
            ->when($viewer->role === Role::Manager && $viewer->branch_id, fn ($q) => $q->where('branch_id', $viewer->branch_id));
    }

    /**
     * Whether a staff member may act on bookings for this branch and employee:
     * their own, or any in a branch they manage.
     */
    public function mayHandle(Membership $actor, int $organizationId, int $branchId, ?int $employeeMembershipId): bool
    {
        return $actor->is_active && $actor->organization_id === $organizationId
            && ($employeeMembershipId === $actor->id || $actor->canManageBranch($branchId));
    }

    /** Staff book for a customer who phoned or walked in. A manager's own booking needs nobody's approval. */
    public function createByStaff(Membership $actor, Customer $customer, int $branchId, int $serviceId, int $employeeMembershipId, CarbonImmutable $startsAt): Booking
    {
        if (! $this->mayHandle($actor, $customer->organization_id, $branchId, $employeeMembershipId)) {
            throw new DomainException('booking.forbidden', 'You cannot book for this employee.', 403);
        }
        $booking = $this->create($actor->organization, $customer, $branchId, $serviceId, $employeeMembershipId, $startsAt, Channel::PhysicalPos);

        if ($booking->requires_approval && $booking->status === BookingStatus::Pending && $actor->canManageBranch($branchId)) {
            $booking = $this->decide($booking, $actor, true);
        }

        return $booking;
    }

    public function cancelByStaff(Booking $booking, Membership $actor): Booking
    {
        if (! $this->mayHandle($actor, $booking->organization_id, $booking->branch_id, $booking->employee_membership_id)) {
            throw new DomainException('booking.forbidden', 'You cannot cancel this booking.', 403);
        }

        return $this->cancel($booking);
    }

    public function rescheduleByStaff(Booking $booking, Membership $actor, CarbonImmutable $startsAt): Booking
    {
        if (! $this->mayHandle($actor, $booking->organization_id, $booking->branch_id, $booking->employee_membership_id)) {
            throw new DomainException('booking.forbidden', 'You cannot move this booking.', 403);
        }

        return $this->reschedule($booking, $startsAt);
    }

    /** Mark the visit as done. The assigned employee or whoever manages the branch may do this. */
    public function complete(Booking $booking, Membership $actor): Booking
    {
        $allowed = $actor->organization_id === $booking->organization_id && $actor->is_active
            && ($booking->employee_membership_id === $actor->id || $actor->canManageBranch($booking->branch_id));
        if (! $allowed) {
            throw new DomainException('booking.forbidden', 'You cannot complete this booking.', 403);
        }
        if ($booking->status !== BookingStatus::Confirmed) {
            throw new DomainException('booking.not_completable', 'Only a confirmed booking can be completed.');
        }

        $booking->update(['status' => BookingStatus::Completed, 'completed_at' => now()]);
        BookingCompleted::dispatch($booking);

        return $booking;
    }

    /** One rating per completed booking; submitting again replaces it. */
    public function leaveFeedback(Booking $booking, int $rating, Channel $channel, ?string $comment = null): Feedback
    {
        if ($booking->status !== BookingStatus::Completed) {
            throw new DomainException('feedback.not_completed', 'Feedback can be left once the visit is completed.');
        }
        if ($rating < 1 || $rating > 5) {
            throw new DomainException('feedback.invalid_rating', 'Rating must be between 1 and 5.');
        }

        return Feedback::updateOrCreate(['booking_id' => $booking->id], [
            'organization_id' => $booking->organization_id,
            'customer_id' => $booking->customer_id,
            'employee_membership_id' => $booking->employee_membership_id,
            'rating' => $rating,
            'channel' => $channel,
        ] + ($comment !== null ? ['comment' => mb_substr(trim($comment), 0, 2000)] : []));
    }

    public function reschedule(Booking $booking, CarbonImmutable $startsAt): Booking
    {
        if (! in_array($booking->status, [BookingStatus::Pending, BookingStatus::Confirmed], true)) {
            throw new DomainException('booking.not_reschedulable', 'This booking can no longer be rescheduled.');
        }
        $startsAt = $startsAt->utc();
        if ($startsAt <= CarbonImmutable::now()) {
            throw new DomainException('booking.in_past', 'The selected time has already passed.');
        }
        $endsAt = $startsAt->addMinutes($booking->service->duration_minutes);
        $this->assertOffered($booking->organization, $booking->branch, $booking->service, $booking->employee, $startsAt);

        return DB::transaction(function () use ($booking, $startsAt, $endsAt) {
            Membership::whereKey($booking->employee_membership_id)->lockForUpdate()->first();
            $this->assertFree($booking->employee_membership_id, $startsAt, $endsAt, $booking->id);
            $booking->update(['starts_at' => $startsAt, 'ends_at' => $endsAt, 'reminder_sent_at' => null]);

            return $booking;
        });
    }

    /** Cancelling never touches money: refunds are a separate, explicit payment operation. */
    public function cancel(Booking $booking): Booking
    {
        if ($booking->status === BookingStatus::Cancelled) {
            return $booking;
        }
        if ($booking->status === BookingStatus::Completed) {
            throw new DomainException('booking.not_cancellable', 'A completed booking cannot be cancelled.');
        }
        $booking->update(['status' => BookingStatus::Cancelled, 'cancelled_at' => now()]);
        BookingCancelled::dispatch($booking);

        return $booking;
    }

    /**
     * Recompute payment totals from the payments table. Called by PaymentService
     * inside the same transaction that changes a payment, so the two cannot drift.
     */
    public function syncPaymentTotals(Booking $booking): void
    {
        $booking = Booking::whereKey($booking->id)->lockForUpdate()->first();
        $captured = $booking->payments()->whereNotNull('succeeded_at')->get();
        $paid = (int) $captured->sum('amount_minor');
        $refunded = (int) $captured->sum('refunded_minor');
        $net = $paid - $refunded;

        $paymentStatus = match (true) {
            $paid === 0 => BookingPaymentStatus::Unpaid,
            $net <= 0 => BookingPaymentStatus::Refunded,
            $net >= $booking->total_minor => BookingPaymentStatus::Paid,
            $booking->deposit_minor > 0 && $net >= $booking->deposit_minor => BookingPaymentStatus::DepositPaid,
            default => BookingPaymentStatus::PartiallyPaid,
        };

        // A booking waiting for a manager is confirmed by the decision, not by money arriving.
        $confirmNow = $booking->status === BookingStatus::Pending && ! $booking->requires_approval && $net >= $booking->deposit_minor && $net > 0;

        $booking->update([
            'paid_minor' => $paid,
            'refunded_minor' => $refunded,
            'payment_status' => $paymentStatus,
            'status' => $confirmNow ? BookingStatus::Confirmed : $booking->status,
            'confirmed_at' => $confirmNow ? now() : $booking->confirmed_at,
        ]);

        if ($confirmNow) {
            BookingConfirmed::dispatch($booking);
        }
    }

    /** @return array{Branch, Service, Membership} all verified to belong to $org */
    private function resolve(Organization $org, int $branchId, int $serviceId, int $employeeMembershipId): array
    {
        $branch = Branch::where('organization_id', $org->id)->where('is_active', true)->find($branchId);
        $service = Service::where('organization_id', $org->id)->where('is_active', true)->find($serviceId);
        $employee = Membership::where('organization_id', $org->id)->where('is_active', true)->where('role', Role::Employee)->find($employeeMembershipId);

        if (! $branch || ! $service || ! $employee) {
            throw new DomainException('booking.invalid_selection', 'Branch, service or employee is not available in this organization.');
        }
        if ($employee->branch_id !== null && $employee->branch_id !== $branch->id) {
            throw new DomainException('booking.employee_wrong_branch', 'This employee does not work at the selected branch.');
        }

        return [$branch, $service, $employee];
    }

    private function assertFree(int $employeeId, CarbonImmutable $start, CarbonImmutable $end, ?int $ignoreBookingId = null): void
    {
        foreach ($this->busyIntervals($employeeId, $start, $end, $ignoreBookingId) as $_) {
            throw new DomainException('booking.slot_taken', 'This time slot is no longer available.');
        }
    }

    /** @return list<array{CarbonImmutable, CarbonImmutable}> */
    private function busyIntervals(int $employeeId, CarbonImmutable $from, CarbonImmutable $to, ?int $ignoreBookingId = null): array
    {
        return Booking::where('employee_membership_id', $employeeId)
            ->where('status', '!=', BookingStatus::Cancelled)
            ->where('starts_at', '<', $to)
            ->where('ends_at', '>', $from)
            ->when($ignoreBookingId, fn ($q) => $q->whereKeyNot($ignoreBookingId))
            ->get(['starts_at', 'ends_at'])
            ->map(fn (Booking $b) => [$b->starts_at->toImmutable(), $b->ends_at->toImmutable()])
            ->all();
    }
}
