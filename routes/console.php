<?php

use App\Domain\Booking\BookingStatus;
use App\Domain\Booking\Models\Booking;
use App\Domain\Booking\UnpaidBookingReleaser;
use App\Domain\Notifications\DomainEventNotifier;
use App\Domain\Notifications\NotificationDispatcher;
use App\Domain\Notifications\NotificationEvent;
use App\Domain\Payments\Models\PaymentProviderAccount;
use App\Domain\Payments\PaymentService;
use App\Domain\Payments\ReconciliationService;
use App\Domain\Reporting\ReportService;
use App\Domain\Shared\Money;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\Models\Organization;
use App\Domain\Tenancy\Role;
use App\Domain\Tenancy\SubscriptionCheckout;
use App\Domain\Workforce\AttendanceService;
use App\Domain\Workforce\TaskService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('payments:recover-bills', function (PaymentService $payments) {
    $this->info("Bills recovered: {$payments->recoverBills()}");
})->purpose('Retry bill creation for payments left without a bill by a provider outage');

Artisan::command('payments:expire-stale', function (PaymentService $payments) {
    $this->info("Payments expired: {$payments->expireStale()}");
})->purpose('Close abandoned checkouts after confirming with the provider that they were not paid');

Artisan::command('payments:reconcile', function (ReconciliationService $reconciliation) {
    PaymentProviderAccount::where('is_active', true)->where('provider', '!=', 'offline')->each(function (PaymentProviderAccount $account) use ($reconciliation) {
        try {
            $run = $reconciliation->reconcileAccount($account);
            $this->info("Account {$account->public_id}: checked {$run->checked}, updated {$run->updated}, unmatched ".count($run->unmatched ?? []));
        } catch (Throwable $e) {
            report($e);
            $this->error("Account {$account->public_id}: {$e->getMessage()}");
        }
    });
})->purpose('Compare local payments with each provider account and apply differences');

Artisan::command('bookings:send-reminders', function (DomainEventNotifier $notifier) {
    Booking::where('status', BookingStatus::Confirmed)->whereNull('reminder_sent_at')
        ->whereBetween('starts_at', [now(), now()->addHours(24)])
        ->each(function (Booking $booking) use ($notifier) {
            $notifier->booking($booking, NotificationEvent::BookingReminder);
            $booking->update(['reminder_sent_at' => now()]);
        });
})->purpose('Remind customers of confirmed bookings starting within 24 hours');

Artisan::command('reports:daily', function (ReportService $reports, NotificationDispatcher $dispatcher) {
    Organization::each(function (Organization $org) use ($reports, $dispatcher) {
        $day = CarbonImmutable::now($org->timezone)->subDay();
        $lines = [];
        foreach ($reports->channels($org, $day->startOfDay()->utc(), $day->endOfDay()->utc()) as $channel => $row) {
            if ($row['bookings'] > 0 || $row['gross_minor'] > 0) {
                $lines[] = "$channel: {$row['bookings']} / ".Money::format($row['revenue_minor'], $org->currency);
            }
        }
        $summary = $day->format('d.m.Y')."\n".($lines ? implode("\n", $lines) : '—');

        Membership::with('user')->where('organization_id', $org->id)->where('role', Role::Owner)->where('is_active', true)->get()
            ->each(fn (Membership $m) => $dispatcher->notify($org, NotificationEvent::DailyReportGenerated, $m->user, ['summary' => $summary], 'daily:'.$day->format('Y-m-d')));
    });
})->purpose('Send each owner yesterday\'s summary by channel');

Artisan::command('attendance:flag-late', function (AttendanceService $attendance) {
    $this->info("Late arrivals flagged: {$attendance->flagLateArrivals()}");
})->purpose('Alert managers about employees who have not checked in for a started shift');

Artisan::command('tasks:flag-overdue', function (TaskService $tasks) {
    $this->info("Overdue tasks flagged: {$tasks->flagOverdue()}");
})->purpose('Alert assignees and managers about tasks past their due time');

Artisan::command('bookings:release-unpaid', function (UnpaidBookingReleaser $releaser) {
    $this->info('Released: '.$releaser->release());
})->purpose('Cancel bookings that never got their prepayment, and unconfirmed ones whose time has come');

Artisan::command('attendance:close-forgotten', function (AttendanceService $attendance) {
    $this->info('Closed: '.$attendance->closeForgotten());
})->purpose('Check out staff who forgot to, at the end of their shift');

Artisan::command('subscriptions:reconcile', function (SubscriptionCheckout $checkout) {
    $this->info('Paid: '.$checkout->reconcile());
})->purpose('Ask the payment provider about subscription invoices that are still open');

Schedule::command('subscriptions:reconcile')->everyTenMinutes()->withoutOverlapping();
Schedule::command('bookings:release-unpaid')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('attendance:close-forgotten')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('attendance:flag-late')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('tasks:flag-overdue')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('payments:recover-bills')->everyMinute()->withoutOverlapping();
Schedule::command('payments:expire-stale')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('payments:reconcile')->hourly()->withoutOverlapping();
Schedule::command('bookings:send-reminders')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('reports:daily')->dailyAt('04:00'); // 09:00 Asia/Tashkent

/*
 * The only way to make a platform operator. Deliberately not possible from
 * the website, so no web session can promote itself or anyone else.
 */
Artisan::command('platform:admin {email} {--revoke}', function (string $email) {
    $user = User::where('email', strtolower($email))->first();
    if (! $user) {
        $this->error("No account with the email {$email}.");

        return 1;
    }
    $user->forceFill(['is_platform_admin' => ! $this->option('revoke')])->save();
    $this->info($this->option('revoke') ? "{$user->email} is no longer a platform admin." : "{$user->email} is now a platform admin.");

    return 0;
})->purpose('Grant or revoke platform (Super Admin) access for an existing account');
