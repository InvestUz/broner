<?php

namespace Tests\Feature;

use App\Domain\Payments\Models\Payment;
use App\Domain\Payments\PaymentMethod;
use App\Domain\Payments\PaymentPurpose;
use App\Domain\Payments\PaymentService;
use App\Domain\Payments\PaymentState;
use App\Domain\Shared\Channel;
use App\Domain\Tenancy\Models\Branch;
use App\Domain\Tenancy\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

class PaymentAuthorizationTest extends IntegrationTestCase
{
    public function test_staff_payment_operations_require_authentication(): void
    {
        $t = $this->tenant('alpha');
        $booking = $this->booking($t);

        $this->postJson("/api/v1/organizations/alpha/bookings/{$booking->reference}/offline-payments", ['amount_minor' => 1000, 'method' => 'cash'])->assertUnauthorized();
        $this->postJson('/api/v1/organizations/alpha/payments/'.Str::uuid().'/refunds', ['amount_minor' => 1000])->assertUnauthorized();
        $this->getJson('/api/v1/organizations/alpha/reports/branch-payments')->assertUnauthorized();

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_staff_of_another_organization_cannot_touch_payments(): void
    {
        $alpha = $this->tenant('alpha');
        $beta = $this->tenant('beta');
        $booking = $this->booking($alpha);
        $payment = app(PaymentService::class)->recordOffline($booking, 5_000_000, PaymentMethod::Cash, $alpha->owner->user);

        Sanctum::actingAs($beta->owner->user);

        // Through Alpha's URL: not a member.
        $this->postJson("/api/v1/organizations/alpha/bookings/{$booking->reference}/offline-payments", ['amount_minor' => 1000, 'method' => 'cash'])
            ->assertForbidden()->assertJsonPath('error.code', 'auth.forbidden');
        $this->postJson("/api/v1/organizations/alpha/payments/{$payment->reference}/refunds", ['amount_minor' => 1000])->assertForbidden();
        $this->getJson('/api/v1/organizations/alpha/reports/channels')->assertForbidden();
        // Through their own URL with Alpha's references: the records do not exist for them.
        $this->postJson("/api/v1/organizations/beta/bookings/{$booking->reference}/offline-payments", ['amount_minor' => 1000, 'method' => 'cash'])->assertNotFound();
        $this->postJson("/api/v1/organizations/beta/payments/{$payment->reference}/refunds", ['amount_minor' => 1000])->assertNotFound();
        $this->postJson("/api/v1/organizations/beta/payments/{$payment->reference}/reconcile")->assertNotFound();

        $this->assertSame(1, Payment::count());
        $this->assertSame(0, $payment->refresh()->refunded_minor);
    }

    public function test_an_employee_cannot_refund_or_read_financial_reports(): void
    {
        $t = $this->tenant('alpha');
        $payment = app(PaymentService::class)->recordOffline($this->booking($t), 5_000_000, PaymentMethod::Cash, $t->owner->user);

        Sanctum::actingAs($t->employee->user);

        $this->postJson("/api/v1/organizations/alpha/payments/{$payment->reference}/refunds", ['amount_minor' => 1000])->assertForbidden();
        $this->getJson('/api/v1/organizations/alpha/reports/branch-payments')->assertForbidden();
        $this->assertSame(PaymentState::Succeeded, $payment->refresh()->state);
    }

    public function test_a_manager_of_one_branch_cannot_record_payments_for_another(): void
    {
        $t = $this->tenant('alpha');
        $north = Branch::create(['organization_id' => $t->org->id, 'name' => 'North']);
        $northManager = $this->staff($t->org, Role::Manager, $north);
        $booking = $this->booking($t); // central branch

        Sanctum::actingAs($northManager->user);
        $this->postJson("/api/v1/organizations/alpha/bookings/{$booking->reference}/offline-payments", ['amount_minor' => 15_000_000, 'method' => 'cash'])
            ->assertForbidden()->assertJsonPath('error.code', 'payment.forbidden');

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_a_deactivated_staff_member_loses_payment_access(): void
    {
        $t = $this->tenant('alpha');
        $booking = $this->booking($t);
        $t->manager->update(['is_active' => false]);

        Sanctum::actingAs($t->manager->user);
        $this->postJson("/api/v1/organizations/alpha/bookings/{$booking->reference}/offline-payments", ['amount_minor' => 1000, 'method' => 'cash'])->assertForbidden();
    }

    public function test_customers_have_no_way_to_declare_a_payment_paid(): void
    {
        $t = $this->tenant('alpha');
        $this->fakeAccount($t);
        $booking = $this->booking($t);
        $payment = app(PaymentService::class)->initiateForBooking($booking, PaymentPurpose::Deposit, Channel::Web);

        // The public payment resource is read-only, and extra fields on checkout are ignored.
        $this->postJson("/api/v1/public/payments/{$payment->reference}", ['state' => 'succeeded'])->assertStatus(405);
        $this->postJson("/api/v1/public/bookings/{$booking->reference}/payments", ['purpose' => 'deposit', 'state' => 'succeeded', 'paid' => true])->assertCreated();
        // "online" cannot be smuggled through the offline endpoint either.
        Sanctum::actingAs($t->manager->user);
        $this->postJson("/api/v1/organizations/alpha/bookings/{$booking->reference}/offline-payments", ['amount_minor' => 5_000_000, 'method' => 'online'])->assertStatus(422);

        $this->assertSame(PaymentState::Pending, $payment->refresh()->state);
        $this->assertSame(0, $booking->refresh()->paid_minor);
    }

    public function test_webhooks_for_unknown_or_inactive_accounts_are_not_processed(): void
    {
        $t = $this->tenant('alpha');
        $account = $this->tezcheckAccount($t, attributes: ['is_active' => false]);

        $this->tezcheckWebhook($account, ['bill_id' => 'link_x', 'amount_minor' => 1])->assertNotFound();
        $this->postJson('/api/webhooks/payments/tezcheck/'.Str::uuid(), [])->assertNotFound();
        $this->postJson("/api/webhooks/payments/unknown/{$account->public_id}", [])->assertNotFound();
    }

    public function test_bot_tokens_and_webhook_secrets_are_encrypted_and_hidden(): void
    {
        $bot = $this->bot($this->tenant('alpha'));

        $raw = DB::table('telegram_bots')->first();
        $this->assertStringNotContainsString('TEST-BOT-TOKEN', $raw->token);
        $this->assertStringNotContainsString(self::TG_SECRET, $raw->webhook_secret);
        $this->assertSame(['id', 'public_id', 'organization_id', 'username', 'is_active', 'created_at', 'updated_at'], array_keys($bot->refresh()->toArray()));
    }
}
