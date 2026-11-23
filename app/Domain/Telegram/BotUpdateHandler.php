<?php

namespace App\Domain\Telegram;

use App\Domain\Booking\BookingService;
use App\Domain\Booking\BookingStatus;
use App\Domain\Booking\Models\Booking;
use App\Domain\Booking\Models\Service;
use App\Domain\Payments\PaymentPurpose;
use App\Domain\Payments\PaymentService;
use App\Domain\Reporting\ReportService;
use App\Domain\Shared\Channel;
use App\Domain\Shared\DomainException;
use App\Domain\Shared\Money;
use App\Domain\Telegram\Models\TelegramBot;
use App\Domain\Telegram\Models\TelegramChat;
use App\Domain\Tenancy\Models\Branch;
use App\Domain\Tenancy\Models\Customer;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\Models\Organization;
use App\Domain\Tenancy\Role;
use App\Domain\Workforce\AttendanceService;
use App\Domain\Workforce\KpiService;
use App\Domain\Workforce\TaskService;
use Carbon\CarbonImmutable;

/**
 * Turns one Telegram update into calls on the shared domain services.
 *
 * This class holds conversation flow and wording only. Every rule about
 * bookings, payments or permissions lives in the services it calls, which
 * are the same ones the web API uses.
 *
 * Tenant isolation: the organization comes from the bot (tenant bot) or from
 * the chat's stored context (shared bot), never from a button payload. Ids
 * arriving in callback data are always re-resolved inside that organization.
 */
class BotUpdateHandler
{
    use StaffBotFlows;

    private TelegramBot $bot;

    private TelegramChat $chat;

    private int $userId;

    private string $locale = 'en';

    /** @var array<string, mixed> */
    private array $from = [];

    public function __construct(
        private readonly TelegramClient $client,
        private readonly TelegramLinkService $links,
        private readonly BookingService $bookings,
        private readonly PaymentService $payments,
        private readonly ReportService $reports,
        private readonly AttendanceService $attendance,
        private readonly TaskService $tasks,
        private readonly KpiService $kpi,
        private readonly AnalyticsAssistant $assistant,
    ) {}

    /** @param array<string, mixed> $update */
    public function handle(TelegramBot $bot, array $update): void
    {
        $message = $update['message'] ?? null;
        $callback = $update['callback_query'] ?? null;
        $from = $message['from'] ?? $callback['from'] ?? null;
        $chatInfo = $message['chat'] ?? $callback['message']['chat'] ?? null;

        // Private chats with humans only; groups and channels are ignored.
        if (! is_array($from) || ! is_array($chatInfo) || ($chatInfo['type'] ?? null) !== 'private' || ($from['is_bot'] ?? false)) {
            return;
        }

        $this->bot = $bot;
        $this->from = $from;
        $this->userId = (int) $from['id'];
        $this->chat = TelegramChat::firstOrCreate(
            ['telegram_bot_id' => $bot->id, 'telegram_user_id' => $this->userId],
            ['language_code' => $from['language_code'] ?? null],
        );
        $this->locale = in_array($this->chat->language_code, ['uz', 'ru', 'en'], true)
            ? $this->chat->language_code
            : ($this->organization()?->default_locale ?? 'en');

        try {
            if ($callback) {
                $this->client->answerCallback($bot, (string) $callback['id']);
                $this->onCallback((string) ($callback['data'] ?? ''));
            } elseif (is_array($message)) {
                $text = trim((string) ($message['text'] ?? $message['caption'] ?? ''));
                // Telegram lists photo sizes smallest first; keep the reference to the largest.
                $photo = is_array($message['photo'] ?? null) ? (end($message['photo'])['file_id'] ?? null) : null;

                if (str_starts_with($text, '/')) {
                    $this->chat->update(['state' => null]); // a command abandons any pending prompt
                    $this->onText($text);
                } elseif (! $this->consumePendingInput($text, $photo) && $text !== '') {
                    $this->menu();
                }
            }
        } catch (DomainException $e) {
            $code = str_replace('.', '_', $e->errorCode);
            $key = collect(["errors.$code", "staff_errors.$code"])
                ->first(fn (string $k) => trans()->has("bot.$k", $this->locale) || trans()->has("bot_staff.$k", $this->locale));
            $this->reply($key ? $this->t($key) : $e->getMessage());
        }
    }

    private function onText(string $text): void
    {
        [$command, $argument] = array_pad(explode(' ', $text, 2), 2, '');

        match (strtolower(explode('@', $command)[0])) {
            '/start' => $this->start(trim($argument)),
            '/help' => $this->staffHelp(),
            '/today' => $this->staffToday(),
            '/schedule' => $this->staffSchedule(),
            '/checkin' => $this->staffCheckIn(),
            '/checkout' => $this->staffCheckOut(),
            '/tasks' => $this->staffTasks(),
            '/kpi' => $this->staffKpi(),
            '/assign' => $this->staffAssign(),
            '/attendance' => $this->staffAttendance(),
            '/summary' => $this->staffSummary(),
            '/branches' => $this->staffBranches(),
            '/team' => $this->staffTeam(),
            '/report' => $this->staffReport(),
            '/ask' => $this->staffAsk(trim($argument)),
            '/unlink' => $this->unlink(),
            default => $this->menu(),
        };
    }

    private function onCallback(string $data): void
    {
        match (true) {
            $data === 'book' => $this->chooseService(),
            $data === 'my' => $this->myBookings(),
            (bool) preg_match('/^svc:(\d+)$/', $data, $m) => $this->chooseBranch((int) $m[1]),
            (bool) preg_match('/^br:(\d+)$/', $data, $m) => $this->chooseEmployee((int) $m[1]),
            (bool) preg_match('/^emp:(\d+)$/', $data, $m) => $this->chooseDay((int) $m[1]),
            (bool) preg_match('/^day:(\d{4}-\d{2}-\d{2})$/', $data, $m) => $this->chooseSlot($m[1]),
            (bool) preg_match('/^slot:(\d{2})(\d{2})$/', $data, $m) => $this->confirmSlot("{$m[1]}:{$m[2]}"),
            (bool) preg_match('/^pay:(\d+):([fd])$/', $data, $m) => $this->pay((int) $m[1], $m[2] === 'd' ? PaymentPurpose::Deposit : PaymentPurpose::Full),
            (bool) preg_match('/^cancel:(\d+)$/', $data, $m) => $this->cancelBooking((int) $m[1]),
            (bool) preg_match('/^rs:(\d+)$/', $data, $m) => $this->startReschedule((int) $m[1]),
            (bool) preg_match('/^fb:(\d+):([1-5])$/', $data, $m) => $this->rateBooking((int) $m[1], (int) $m[2]),
            (bool) preg_match('/^(ap|rj):(\d+)$/', $data, $m) => $this->decideBooking((int) $m[2], $m[1] === 'ap'),
            (bool) preg_match('/^done:(\d+)$/', $data, $m) => $this->completeBooking((int) $m[1]),
            (bool) preg_match('/^tk:(\d+):([sdc])$/', $data, $m) => $this->taskAction((int) $m[1], $m[2]),
            (bool) preg_match('/^rep:(\d+)$/', $data, $m) => $this->startTaskReport((int) $m[1]),
            (bool) preg_match('/^as:(\d+)$/', $data, $m) => $this->chooseAssignee((int) $m[1]),
            default => $this->menu(),
        };
    }

    // ---- customer flow -------------------------------------------------

    private function start(string $payload): void
    {
        if (str_starts_with($payload, 'link_')) {
            $link = $this->links->redeem(substr($payload, 5), $this->bot, $this->userId);
            $this->chat->update(['current_organization_id' => $link->organization_id, 'state' => null]);
            $this->reply($this->t('linked', ['organization' => $link->membership->organization->name, 'role' => $link->membership->role->value]));

            return;
        }

        // On the shared bot a deep link selects the tenant. On a tenant's own bot the payload is ignored.
        if ($this->bot->organization_id === null && str_starts_with($payload, 'org_')) {
            $org = Organization::where('slug', substr($payload, 4))->first();
            if ($org) {
                $this->chat->update(['current_organization_id' => $org->id, 'state' => null]);
                $this->chat->refresh();
            }
        }

        $this->menu();
    }

    private function menu(): void
    {
        $org = $this->requireOrganization();
        $this->customer();
        $this->reply($this->t('welcome', ['organization' => $org->name]), [
            [['text' => $this->t('btn_book'), 'callback_data' => 'book']],
            [['text' => $this->t('btn_my'), 'callback_data' => 'my']],
        ]);
    }

    private function chooseService(): void
    {
        $org = $this->requireOrganization();
        $this->chat->update(['state' => null]);
        $rows = Service::where('organization_id', $org->id)->where('is_active', true)->orderBy('name')->get()
            ->map(fn (Service $s) => [['text' => "{$s->name} — ".Money::format($s->price_minor, $org->currency), 'callback_data' => "svc:{$s->id}"]])->all();
        $this->reply($this->t($rows ? 'choose_service' : 'nothing_available'), $rows);
    }

    private function chooseBranch(int $serviceId): void
    {
        $org = $this->requireOrganization();
        Service::where('organization_id', $org->id)->where('is_active', true)->findOr($serviceId, fn () => throw $this->invalidSelection());
        $this->chat->remember(['service_id' => $serviceId]);
        $rows = Branch::where('organization_id', $org->id)->where('is_active', true)->orderBy('name')->get()
            ->map(fn (Branch $b) => [['text' => $b->name, 'callback_data' => "br:{$b->id}"]])->all();
        $this->reply($this->t($rows ? 'choose_branch' : 'nothing_available'), $rows);
    }

    private function chooseEmployee(int $branchId): void
    {
        $org = $this->requireOrganization();
        Branch::where('organization_id', $org->id)->where('is_active', true)->findOr($branchId, fn () => throw $this->invalidSelection());
        $this->chat->remember(['branch_id' => $branchId]);
        $rows = Membership::with('user')->where('organization_id', $org->id)->where('is_active', true)->where('role', Role::Employee)
            ->where(fn ($q) => $q->where('branch_id', $branchId)->orWhereNull('branch_id'))->get()
            ->map(fn (Membership $m) => [['text' => $m->user->name, 'callback_data' => "emp:{$m->id}"]])->all();
        $this->reply($this->t($rows ? 'choose_employee' : 'nothing_available'), $rows);
    }

    private function chooseDay(?int $employeeId = null): void
    {
        $org = $this->requireOrganization();
        if ($employeeId !== null) {
            Membership::where('organization_id', $org->id)->where('is_active', true)->findOr($employeeId, fn () => throw $this->invalidSelection());
            $this->chat->remember(['employee_id' => $employeeId]);
        }
        $today = CarbonImmutable::now($org->timezone);
        $rows = [];
        for ($i = 0; $i < 7; $i++) {
            $day = $today->addDays($i);
            $rows[] = [['text' => $day->format('d.m (D)'), 'callback_data' => 'day:'.$day->format('Y-m-d')]];
        }
        $this->reply($this->t('choose_day'), $rows);
    }

    private function chooseSlot(string $date): void
    {
        $org = $this->requireOrganization();
        [$branchId, $serviceId, $employeeId] = $this->draft();
        $this->chat->remember(['date' => $date]);

        $slots = $this->bookings->availableSlots($org, $branchId, $serviceId, $employeeId, $date);
        $buttons = array_map(function (CarbonImmutable $slot) use ($org) {
            $local = $slot->setTimezone($org->timezone);

            return ['text' => $local->format('H:i'), 'callback_data' => 'slot:'.$local->format('Hi')];
        }, $slots);
        $this->reply($this->t($buttons ? 'choose_slot' : 'no_slots'), array_chunk($buttons, 4));
    }

    private function confirmSlot(string $time): void
    {
        $org = $this->requireOrganization();
        [$branchId, $serviceId, $employeeId] = $this->draft();
        $date = $this->chat->recall('date') ?? throw $this->invalidSelection();
        $startsAt = CarbonImmutable::parse("$date $time", $org->timezone);

        if ($rescheduleId = $this->chat->recall('reschedule_id')) {
            $booking = $this->bookings->reschedule($this->ownBooking((int) $rescheduleId), $startsAt);
            $this->chat->update(['state' => null]);
            $this->reply($this->t('rescheduled', ['time' => $this->localTime($booking, $org)]));

            return;
        }

        $booking = $this->bookings->create($org, $this->customer(), $branchId, $serviceId, $employeeId, $startsAt, Channel::TelegramBot);
        $this->chat->update(['state' => null]);
        $this->reply(
            $this->t('booked', [
                'service' => $booking->service->name,
                'time' => $this->localTime($booking, $org),
                'total' => Money::format($booking->total_minor, $booking->currency),
            ]),
            $this->payButtons($booking),
        );
    }

    private function pay(int $bookingId, PaymentPurpose $purpose): void
    {
        $payment = $this->payments->initiateForBooking($this->ownBooking($bookingId), $purpose, Channel::TelegramBot);

        if ($payment->payment_url === null) {
            $this->reply($this->t('pay_later'));

            return;
        }
        $this->reply(
            $this->t('pay_prompt', ['amount' => Money::format($payment->amount_minor, $payment->currency)]),
            [[['text' => $this->t('btn_pay_now'), 'url' => $payment->payment_url]]],
        );
    }

    private function myBookings(): void
    {
        $org = $this->requireOrganization();
        $bookings = Booking::with('service')->where('organization_id', $org->id)->where('customer_id', $this->customer()->id)
            ->whereIn('status', [BookingStatus::Pending, BookingStatus::Confirmed])->where('starts_at', '>', now())
            ->orderBy('starts_at')->limit(10)->get();

        if ($bookings->isEmpty()) {
            $this->reply($this->t('no_bookings'), [[['text' => $this->t('btn_book'), 'callback_data' => 'book']]]);

            return;
        }
        foreach ($bookings as $booking) {
            $this->reply(
                $this->t('booking_line', [
                    'service' => $booking->service->name,
                    'time' => $this->localTime($booking, $org),
                    'status' => $booking->status->value,
                    'payment' => $booking->payment_status->value,
                ]),
                array_merge($this->payButtons($booking), [[
                    ['text' => $this->t('btn_reschedule'), 'callback_data' => "rs:{$booking->id}"],
                    ['text' => $this->t('btn_cancel'), 'callback_data' => "cancel:{$booking->id}"],
                ]]),
            );
        }
    }

    private function cancelBooking(int $bookingId): void
    {
        $this->bookings->cancel($this->ownBooking($bookingId));
        $this->reply($this->t('cancelled'));
    }

    private function startReschedule(int $bookingId): void
    {
        $booking = $this->ownBooking($bookingId);
        $this->chat->update(['state' => [
            'reschedule_id' => $booking->id,
            'service_id' => $booking->service_id,
            'branch_id' => $booking->branch_id,
            'employee_id' => $booking->employee_membership_id,
        ]]);
        $this->chooseDay();
    }

    // ---- staff flow ----------------------------------------------------

    private function staffReport(): void
    {
        $membership = $this->requireStaff([Role::Owner, Role::Manager]);
        $org = $membership->organization;
        $from = CarbonImmutable::now($org->timezone)->startOfDay()->utc();

        $lines = [];
        foreach ($this->reports->channels($org, $from, now()) as $channel => $row) {
            if ($row['bookings'] > 0 || $row['gross_minor'] > 0) {
                $lines[] = "$channel: {$row['bookings']} / ".Money::format($row['revenue_minor'], $org->currency);
            }
        }
        $this->reply($this->t('report_header')."\n".($lines ? implode("\n", $lines) : $this->t('report_empty')));
    }

    private function unlink(): void
    {
        if ($membership = $this->links->staffMembership($this->bot, $this->userId, $this->chat->current_organization_id)) {
            $this->links->revoke($membership);
        }
        if ($org = $this->organization()) {
            Customer::where('organization_id', $org->id)->where('telegram_user_id', $this->userId)->update(['telegram_revoked_at' => now()]);
        }
        $this->reply($this->t('unlinked'));
    }

    // ---- helpers -------------------------------------------------------

    private function organization(): ?Organization
    {
        return $this->bot->organization_id !== null ? $this->bot->organization : $this->chat->organization;
    }

    private function requireOrganization(): Organization
    {
        return $this->organization() ?? throw new DomainException('telegram.no_organization', 'Open the booking link you received from the business to get started.');
    }

    private function customer(): Customer
    {
        $customer = Customer::firstOrCreate(
            ['organization_id' => $this->requireOrganization()->id, 'telegram_user_id' => $this->userId],
            ['name' => trim(($this->from['first_name'] ?? '').' '.($this->from['last_name'] ?? '')) ?: 'Telegram user', 'locale' => $this->locale],
        );
        // Messaging the bot again re-establishes the link after an /unlink.
        if ($customer->telegram_bot_id !== $this->bot->id || $customer->telegram_revoked_at !== null) {
            $customer->update(['telegram_bot_id' => $this->bot->id, 'telegram_revoked_at' => null]);
        }

        return $customer;
    }

    /** A booking is only ever addressed through its owner and tenant, whatever id the button carried. */
    private function ownBooking(int $bookingId): Booking
    {
        return Booking::where('organization_id', $this->requireOrganization()->id)
            ->where('customer_id', $this->customer()->id)
            ->findOr($bookingId, fn () => throw new DomainException('booking.not_found', 'Booking not found.', 404));
    }

    /** @param list<Role>|null $roles */
    private function requireStaff(?array $roles = null): Membership
    {
        $membership = $this->links->staffMembership($this->bot, $this->userId, $this->chat->current_organization_id);
        if (! $membership || ($roles !== null && ! in_array($membership->role, $roles, true))) {
            throw new DomainException('telegram.not_staff', 'This command is available to linked staff accounts only.', 403);
        }

        return $membership;
    }

    /** @return array{int, int, int} branch, service, employee ids of the booking being drafted */
    private function draft(): array
    {
        $ids = [$this->chat->recall('branch_id'), $this->chat->recall('service_id'), $this->chat->recall('employee_id')];
        if (in_array(null, $ids, true)) {
            throw $this->invalidSelection();
        }

        return array_map('intval', $ids);
    }

    /** @return list<list<array{text: string, callback_data: string}>> */
    private function payButtons(Booking $booking): array
    {
        $outstanding = $booking->outstandingMinor();
        if (! config('payments.customer_payments') || $outstanding === 0 || ! in_array($booking->status, [BookingStatus::Pending, BookingStatus::Confirmed], true)) {
            return [];
        }
        $rows = [];
        $depositDue = $booking->deposit_minor - ($booking->paid_minor - $booking->refunded_minor);
        if ($depositDue > 0 && $depositDue < $outstanding) {
            $rows[] = [['text' => $this->t('btn_pay_deposit', ['amount' => Money::format($depositDue, $booking->currency)]), 'callback_data' => "pay:{$booking->id}:d"]];
        }
        $rows[] = [['text' => $this->t('btn_pay_full', ['amount' => Money::format($outstanding, $booking->currency)]), 'callback_data' => "pay:{$booking->id}:f"]];

        return $rows;
    }

    private function invalidSelection(): DomainException
    {
        return new DomainException('booking.invalid_selection', 'That option is not available. Please start again.');
    }

    private function localTime(Booking $booking, Organization $org): string
    {
        return $booking->starts_at->setTimezone($org->timezone)->format('d.m.Y H:i');
    }

    /** @param array<string, string> $replace */
    private function t(string $key, array $replace = []): string
    {
        // Customer wording lives in bot.php, staff wording in bot_staff.php.
        $group = trans()->has("bot.$key", $this->locale) ? 'bot' : 'bot_staff';

        return __("$group.$key", $replace, $this->locale);
    }

    private function reply(string $text, array $keyboard = []): void
    {
        $this->client->sendMessage($this->bot, $this->userId, $text, $keyboard);
    }
}
