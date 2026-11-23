<?php

namespace App\Domain\Tenancy;

use App\Domain\Shared\DomainException;
use App\Domain\Tenancy\Models\Organization;
use App\Domain\Tenancy\Models\SubscriptionPayment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What a business pays the platform for using it. The platform operator
 * decides per business: free, or a monthly price. Payments are recorded by
 * the operator when the money arrives; each one extends the paid period.
 *
 * A paid business that has not paid stops taking new bookings after a short
 * grace period. Nothing is deleted and staff can still sign in.
 */
class SubscriptionService
{
    public const FREE = 'free';

    public const PAID = 'paid';

    /** Choose the plan. A business moved to "paid" is covered until today, so the grace period is its time to pay. */
    public function setPlan(Organization $org, string $plan, int $monthlyPriceMinor): Organization
    {
        if ($plan === self::PAID && $monthlyPriceMinor <= 0) {
            throw new DomainException('subscription.price_required', 'A paid plan needs a monthly price.');
        }

        $org->update([
            'billing_plan' => $plan,
            'billing_price_minor' => $plan === self::PAID ? $monthlyPriceMinor : 0,
            'paid_until' => $plan === self::PAID ? ($org->paid_until ?? $this->today($org)) : $org->paid_until,
        ]);

        return $org;
    }

    /** Record money received from the business. The months start the day after what is already paid, or today if that has lapsed. */
    public function recordPayment(Organization $org, int $amountMinor, int $months, string $method, User $recordedBy, ?string $note = null): SubscriptionPayment
    {
        if ($org->billing_plan !== self::PAID) {
            throw new DomainException('subscription.not_paid_plan', 'This business is on the free plan. Switch it to a paid plan first.');
        }

        return DB::transaction(function () use ($org, $amountMinor, $months, $method, $recordedBy, $note) {
            $org = Organization::whereKey($org->id)->lockForUpdate()->first();
            $today = $this->today($org);
            $paidUntil = $org->paid_until ? CarbonImmutable::parse($org->paid_until) : null;
            $from = $paidUntil && $paidUntil->gte($today) ? $paidUntil->addDay() : $today;
            $to = $from->addMonthsNoOverflow($months)->subDay();

            $org->update(['paid_until' => $to]);

            return SubscriptionPayment::create([
                'organization_id' => $org->id,
                'amount_minor' => $amountMinor,
                'currency' => $org->currency,
                'months' => $months,
                'period_from' => $from,
                'period_to' => $to,
                'method' => $method,
                'note' => $note,
                'recorded_by_user_id' => $recordedBy->id,
            ]);
        });
    }

    /** free | active | grace (paid period over, still working) | suspended (no new bookings). */
    public function status(Organization $org): string
    {
        if ($org->billing_plan !== self::PAID) {
            return 'free';
        }
        $today = $this->today($org);
        $paidUntil = $org->paid_until ? CarbonImmutable::parse($org->paid_until) : $today->subDay();

        return match (true) {
            $paidUntil->gte($today) => 'active',
            $paidUntil->addDays((int) config('billing.grace_days'))->gte($today) => 'grace',
            default => 'suspended',
        };
    }

    public function isSuspended(Organization $org): bool
    {
        return $this->status($org) === 'suspended';
    }

    /**
     * @return array{plan: string, monthly_price_minor: int, currency: string, paid_until: string|null, status: string, grace_days: int}
     */
    public function summary(Organization $org): array
    {
        return [
            'plan' => $org->billing_plan,
            'monthly_price_minor' => (int) $org->billing_price_minor,
            'currency' => $org->currency,
            'paid_until' => $org->paid_until ? CarbonImmutable::parse($org->paid_until)->format('Y-m-d') : null,
            'status' => $this->status($org),
            'grace_days' => (int) config('billing.grace_days'),
        ];
    }

    private function today(Organization $org): CarbonImmutable
    {
        return CarbonImmutable::now($org->timezone)->startOfDay();
    }
}
