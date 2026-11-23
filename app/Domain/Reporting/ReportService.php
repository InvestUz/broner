<?php

namespace App\Domain\Reporting;

use App\Domain\Shared\Channel;
use App\Domain\Tenancy\Models\Organization;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class ReportService
{
    /**
     * Activity, conversion and revenue per originating channel.
     *
     * @return array<string, array{bookings: int, cancelled: int, paid_bookings: int, conversion_bps: int, gross_minor: int, refunded_minor: int, revenue_minor: int}>
     */
    public function channels(Organization $org, CarbonInterface $from, CarbonInterface $to): array
    {
        $report = [];
        foreach (Channel::cases() as $channel) {
            $report[$channel->value] = ['bookings' => 0, 'cancelled' => 0, 'paid_bookings' => 0, 'conversion_bps' => 0, 'gross_minor' => 0, 'refunded_minor' => 0, 'revenue_minor' => 0];
        }

        $bookings = DB::table('bookings')->where('organization_id', $org->id)->whereBetween('created_at', [$from, $to])
            ->selectRaw("channel, count(*) as bookings, sum(case when status = 'cancelled' then 1 else 0 end) as cancelled, sum(case when paid_minor > refunded_minor then 1 else 0 end) as paid_bookings")
            ->groupBy('channel')->get();
        foreach ($bookings as $row) {
            $report[$row->channel]['bookings'] = (int) $row->bookings;
            $report[$row->channel]['cancelled'] = (int) $row->cancelled;
            $report[$row->channel]['paid_bookings'] = (int) $row->paid_bookings;
            $report[$row->channel]['conversion_bps'] = intdiv((int) $row->paid_bookings * 10000, max(1, (int) $row->bookings));
        }

        $payments = DB::table('payments')->where('organization_id', $org->id)->whereBetween('succeeded_at', [$from, $to])
            ->selectRaw('channel, sum(amount_minor) as gross, sum(refunded_minor) as refunded')
            ->groupBy('channel')->get();
        foreach ($payments as $row) {
            $report[$row->channel]['gross_minor'] = (int) $row->gross;
            $report[$row->channel]['refunded_minor'] = (int) $row->refunded;
            $report[$row->channel]['revenue_minor'] = (int) $row->gross - (int) $row->refunded;
        }

        return $report;
    }

    /**
     * Captured payments per branch and method, with gross, provider fees,
     * platform fees and net merchant proceeds kept apart. A payment whose
     * provider fee has not been reported yet is counted in fee_unknown rather
     * than silently treated as free.
     *
     * @return list<array{branch_id: int, method: string, payments: int, gross_minor: int, provider_fees_minor: int, fee_unknown: int, platform_fees_minor: int, refunded_minor: int, net_minor: int}>
     */
    public function branchPayments(Organization $org, CarbonInterface $from, CarbonInterface $to, ?int $branchId = null): array
    {
        return DB::table('payments')->where('organization_id', $org->id)->whereBetween('succeeded_at', [$from, $to])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->selectRaw('branch_id, method, count(*) as payments, sum(amount_minor) as gross, sum(coalesce(provider_fee_minor, 0)) as fees, sum(case when provider_fee_minor is null then 1 else 0 end) as fee_unknown, sum(platform_fee_minor) as platform, sum(refunded_minor) as refunded')
            ->groupBy('branch_id', 'method')->orderBy('branch_id')->orderBy('method')->get()
            ->map(fn ($row) => [
                'branch_id' => (int) $row->branch_id,
                'method' => $row->method,
                'payments' => (int) $row->payments,
                'gross_minor' => (int) $row->gross,
                'provider_fees_minor' => (int) $row->fees,
                'fee_unknown' => (int) $row->fee_unknown,
                'platform_fees_minor' => (int) $row->platform,
                'refunded_minor' => (int) $row->refunded,
                'net_minor' => (int) $row->gross - (int) $row->fees - (int) $row->platform - (int) $row->refunded,
            ])->all();
    }
}
