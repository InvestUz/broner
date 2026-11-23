<?php

namespace Tests\Feature;

use App\Domain\Payments\Gateways\Data\PaymentSnapshot;
use App\Domain\Payments\PaymentState;
use App\Domain\Tenancy\Models\SubscriptionInvoice;
use App\Domain\Tenancy\Models\SubscriptionPayment;
use App\Domain\Tenancy\SubscriptionService;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/**
 * A business pays its subscription online, to the platform's own provider
 * account. The test clock is 2026-11-20 10:00 in Tashkent; alpha is on the
 * paid plan at 300 000 a month, covered until today.
 */
class SubscriptionCheckoutTest extends IntegrationTestCase
{
    private const CHECKOUT = '/api/v1/organizations/alpha/admin/subscription/checkout';

    private const SECRET = 'platform-webhook-secret';

    private object $alpha;

    protected function setUp(): void
    {
        parent::setUp();
        config(['billing.provider' => 'fake', 'billing.webhook_secret' => self::SECRET]);
        $this->alpha = $this->tenant('alpha');
        app(SubscriptionService::class)->setPlan($this->alpha->org, 'paid', 30_000_000);
    }

    /** What the platform's provider would send about a bill, signed (or not) with the platform's secret. */
    private function providerNotice(string $billId, string $state, ?string $secret = self::SECRET): TestResponse
    {
        $body = json_encode(['id' => 'evt_'.$billId.'_'.$state, 'state' => $state, 'bill_id' => $billId]);

        return $this->call('POST', '/api/webhooks/platform-payments', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_FAKE_SIGNATURE' => hash_hmac('sha256', $body, (string) $secret),
        ], $body);
    }

    private function startCheckout(int $months = 3): SubscriptionInvoice
    {
        Sanctum::actingAs($this->alpha->owner->user);
        $reference = $this->postJson(self::CHECKOUT, ['months' => $months])->assertCreated()->json('invoice.reference');

        return SubscriptionInvoice::where('reference', $reference)->sole();
    }

    public function test_starting_checkout_gives_a_pay_address_and_extends_nothing_by_itself(): void
    {
        Sanctum::actingAs($this->alpha->owner->user);

        $first = $this->postJson(self::CHECKOUT, ['months' => 3, 'return_url' => 'https://broner.test/staff/alpha?tab=admin'])->assertCreated()
            ->assertJsonPath('invoice.amount_minor', 90_000_000)
            ->assertJsonPath('invoice.months', 3);
        $this->assertStringStartsWith('https://pay.fake.test/', $first->json('invoice.payment_url'));

        // A second click resumes the same invoice instead of billing twice.
        $this->postJson(self::CHECKOUT, ['months' => 3])->assertCreated()->assertJsonPath('invoice.reference', $first->json('invoice.reference'));
        $this->assertSame(1, $this->fakeGateway->createCalls);

        $this->postJson(self::CHECKOUT, ['months' => 5])->assertJsonValidationErrors('months');

        // Opening the page again, as the browser does after checkout, changes nothing while the provider says unpaid.
        $this->getJson('/api/v1/organizations/alpha/admin')->assertOk()
            ->assertJsonPath('subscription.online_payment_available', true)
            ->assertJsonPath('subscription.paid_until', '2026-11-20');
        $this->assertSame(0, SubscriptionPayment::count());
    }

    public function test_the_provider_confirming_payment_extends_the_paid_period_exactly_once(): void
    {
        $invoice = $this->startCheckout(3);
        $this->fakeGateway->setState($invoice->provider_bill_id, PaymentState::Succeeded, feeMinor: 0);

        $this->providerNotice($invoice->provider_bill_id, 'succeeded')->assertOk()->assertJsonPath('result', 'paid');
        $this->providerNotice($invoice->provider_bill_id, 'succeeded')->assertOk()->assertJsonPath('result', 'noop'); // delivered again

        $payment = SubscriptionPayment::sole();
        $this->assertSame([90_000_000, 3, 'online'], [$payment->amount_minor, $payment->months, $payment->method]);
        $this->assertSame('2027-02-20', $this->alpha->org->refresh()->paid_until->format('Y-m-d'));
        $this->assertSame('paid', $invoice->refresh()->state);
        $this->assertSame($payment->id, $invoice->subscription_payment_id);
    }

    public function test_a_notice_with_a_wrong_signature_is_rejected_and_changes_nothing(): void
    {
        $invoice = $this->startCheckout();
        $this->fakeGateway->setState($invoice->provider_bill_id, PaymentState::Succeeded, feeMinor: 0);

        $this->providerNotice($invoice->provider_bill_id, 'succeeded', 'someone-elses-secret')->assertUnauthorized();
        // A tenant's own provider secret is no use against the platform's endpoint either.
        $this->providerNotice($invoice->provider_bill_id, 'succeeded', 'fake_secret')->assertUnauthorized();

        $this->assertSame('pending', $invoice->refresh()->state);
        $this->assertSame(0, SubscriptionPayment::count());
    }

    public function test_a_payment_found_by_asking_the_provider_counts_when_the_notice_never_arrives(): void
    {
        $invoice = $this->startCheckout(1);
        $this->fakeGateway->setState($invoice->provider_bill_id, PaymentState::Succeeded, feeMinor: 0);

        // The owner comes back from checkout; the page asks, and the server asks the provider.
        $this->getJson('/api/v1/organizations/alpha/admin')->assertOk()
            ->assertJsonPath('subscription.paid_until', '2026-12-20')
            ->assertJsonPath('subscription.payments.0.method', 'online');

        $this->artisan('subscriptions:reconcile')->assertSuccessful(); // and the scheduled check does not count it again
        $this->assertSame(1, SubscriptionPayment::count());
    }

    public function test_money_that_does_not_match_the_invoice_is_held_for_review_instead_of_extending(): void
    {
        $invoice = $this->startCheckout(3);
        $this->fakeGateway->bills[$invoice->provider_bill_id]['snapshot'] = new PaymentSnapshot(
            PaymentState::Succeeded, 'succeeded', $invoice->provider_bill_id, amountMinor: 1_000, livemode: true,
        );

        $this->providerNotice($invoice->provider_bill_id, 'succeeded')->assertOk()->assertJsonPath('result', 'review');

        $this->assertSame('amount_mismatch', $invoice->refresh()->review_reason);
        $this->assertSame(0, SubscriptionPayment::count());
        $this->assertSame('2026-11-20', $this->alpha->org->refresh()->paid_until->format('Y-m-d'));
    }

    public function test_a_failed_payment_closes_the_invoice_and_a_new_one_can_be_started(): void
    {
        $invoice = $this->startCheckout(1);
        $this->fakeGateway->setState($invoice->provider_bill_id, PaymentState::Failed);

        $this->providerNotice($invoice->provider_bill_id, 'failed')->assertOk()->assertJsonPath('result', 'closed');
        $this->assertSame('failed', $invoice->refresh()->state);

        $this->assertNotSame($invoice->reference, $this->startCheckout(1)->reference);
    }

    public function test_only_the_owner_of_a_paid_business_can_start_paying(): void
    {
        $beta = $this->tenant('beta');

        $this->postJson(self::CHECKOUT, ['months' => 1])->assertUnauthorized();

        Sanctum::actingAs($this->alpha->manager->user);
        $this->postJson(self::CHECKOUT, ['months' => 1])->assertForbidden();

        Sanctum::actingAs($beta->owner->user);
        $this->postJson(self::CHECKOUT, ['months' => 1])->assertForbidden(); // another business's subscription
        $this->postJson('/api/v1/organizations/beta/admin/subscription/checkout', ['months' => 1])
            ->assertStatus(422)->assertJsonPath('error.code', 'subscription.not_paid_plan'); // beta is free

        $this->assertSame(0, SubscriptionInvoice::count());
    }

    public function test_without_a_platform_provider_account_owners_are_told_to_contact_the_platform(): void
    {
        config(['billing.provider' => null]);
        Sanctum::actingAs($this->alpha->owner->user);

        $this->getJson('/api/v1/organizations/alpha/admin')->assertJsonPath('subscription.online_payment_available', false);
        $this->postJson(self::CHECKOUT, ['months' => 1])->assertStatus(422)->assertJsonPath('error.code', 'subscription.online_unavailable');
        $this->providerNotice('fake_bill_1', 'succeeded')->assertNotFound();
    }
}
