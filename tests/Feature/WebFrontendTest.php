<?php

namespace Tests\Feature;

use App\Domain\Booking\Models\Booking;
use App\Domain\Tenancy\Role;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/** The web pages, staff sign-in, and the API the workspace page reads its day from. */
class WebFrontendTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_pages_are_in_uzbek_by_default_and_in_the_language_the_visitor_chooses(): void
    {
        // A browser whose languages we do not have gets Uzbek.
        $this->get('/', ['Accept-Language' => 'de-DE,de;q=0.9'])->assertOk()->assertSee('Xodimlar uchun kirish')->assertSee('lang="uz"', false);
        $this->get('/', ['Accept-Language' => 'ru-RU,ru;q=0.9'])->assertSee('Вход для сотрудников');

        // The switcher remembers the choice and returns to the page the visitor was on.
        $this->from('/staff/login')->get('/locale/ru')->assertRedirect('/staff/login')->assertCookie('locale', 'ru');
        $this->withCookie('locale', 'ru')->get('/staff/login')->assertSee('Войдите в рабочий кабинет');
        $this->withCookie('locale', 'en')->get('/staff/login')->assertSee('Sign in to your workspace');

        $this->withCookie('locale', 'ru')->get('/no-such-page')->assertNotFound()->assertSee('По этому адресу ничего нет.');
        $this->get('/locale/de')->assertNotFound();
        // A link from elsewhere cannot use the switcher to send people off the site.
        $this->from('https://evil.example/phish')->get('/locale/uz')->assertRedirect('/');
    }

    public function test_sign_in_errors_follow_the_chosen_language(): void
    {
        $t = $this->tenant('alpha');

        $this->withCookie('locale', 'ru')->post('/staff/login', ['email' => $t->owner->user->email, 'password' => 'wrong'])
            ->assertSessionHasErrors(['email' => 'Неверный email или пароль.']);
    }

    public function test_a_business_page_exists_only_for_a_real_business(): void
    {
        $this->tenant('alpha');

        $this->get('/b/alpha')->assertOk()->assertSee('Alpha')->assertSee('data-org="alpha"', false);
        $this->get('/b/nobody')->assertNotFound();
    }

    public function test_a_booking_page_opens_by_reference_and_the_api_names_what_was_booked(): void
    {
        $t = $this->tenant('alpha');
        $booking = $this->booking($t);

        $this->get("/booking/{$booking->reference}")->assertOk()->assertSee($booking->reference);
        $this->get('/booking/'.Str::uuid())->assertNotFound();

        $this->getJson("/api/v1/public/bookings/{$booking->reference}")->assertOk()
            ->assertJsonPath('booking.service', 'Haircut')
            ->assertJsonPath('booking.branch.name', 'alpha central')
            ->assertJsonPath('booking.employee', $t->employee->user->name)
            ->assertJsonPath('booking.organization.slug', 'alpha')
            ->assertJsonPath('booking.feedback_left', false);
    }

    public function test_staff_sign_in_opens_their_workspace(): void
    {
        $t = $this->tenant('alpha');

        $this->post('/staff/login', ['email' => $t->employee->user->email, 'password' => 'password'])
            ->assertRedirect('/staff');
        $this->assertAuthenticatedAs($t->employee->user);

        $this->get('/staff')->assertRedirect('/staff/alpha');
        $this->get('/staff/alpha')->assertOk()->assertViewHas('workspace', fn (array $w) => $w['role'] === 'employee' && $w['membershipId'] === $t->employee->id);
    }

    public function test_a_wrong_password_is_refused_and_repeated_attempts_are_locked_out(): void
    {
        $t = $this->tenant('alpha');
        $attempt = ['email' => $t->owner->user->email, 'password' => 'not-the-password'];

        $this->post('/staff/login', $attempt)->assertSessionHasErrors(['email' => 'The email or password is not correct.']);
        $this->assertGuest();

        for ($i = 0; $i < 4; $i++) {
            $this->post('/staff/login', $attempt);
        }

        // The sixth attempt is refused even with the right password.
        $this->post('/staff/login', ['password' => 'password'] + $attempt)->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_the_workspace_is_closed_to_guests_and_to_staff_of_another_business(): void
    {
        $alpha = $this->tenant('alpha');
        $this->tenant('beta');

        $this->get('/staff/alpha')->assertRedirect('/staff/login');

        $this->actingAs($alpha->owner->user);
        $this->get('/staff/beta')->assertNotFound();
        $this->get('/staff/no-such-business')->assertNotFound();
    }

    public function test_someone_removed_from_a_business_loses_its_workspace(): void
    {
        $t = $this->tenant('alpha');
        $t->employee->update(['is_active' => false]);

        $this->actingAs($t->employee->user)->get('/staff/alpha')->assertNotFound();
    }

    public function test_the_day_is_scoped_to_what_each_role_may_see(): void
    {
        $t = $this->tenant('alpha');
        $colleague = $this->staff($t->org, Role::Employee, $t->branch);
        $mine = $this->booking($t, hoursFromNow: 2);
        $theirs = $this->booking($t, hoursFromNow: 4, employee: $colleague);
        $tomorrow = $this->booking($t, hoursFromNow: 26);
        $cancelled = $this->booking($t, hoursFromNow: 6);
        $cancelled->update(['status' => 'cancelled']);

        Sanctum::actingAs($t->employee->user);
        $this->getJson('/api/v1/organizations/alpha/appointments')->assertOk()
            ->assertJsonPath('date', '2026-11-20')
            ->assertJsonCount(1, 'appointments')
            ->assertJsonPath('appointments.0.reference', $mine->reference)
            ->assertJsonPath('appointments.0.customer.name', 'Customer')
            ->assertJsonCount(0, 'awaiting_approval');
        $this->getJson('/api/v1/organizations/alpha/appointments?date=2026-11-21')->assertOk()
            ->assertJsonPath('appointments.0.reference', $tomorrow->reference);

        Sanctum::actingAs($t->manager->user);
        $this->getJson('/api/v1/organizations/alpha/appointments')->assertOk()
            ->assertJsonPath('appointments.*.reference', [$mine->reference, $theirs->reference]);
    }

    public function test_bookings_awaiting_approval_are_listed_for_managers_only(): void
    {
        $t = $this->tenant('alpha', ['require_booking_approval' => true]);
        $t->service->update(['deposit_minor' => 0]); // approval applies to bookings that need no prepayment
        $waiting = $this->booking($t, hoursFromNow: 48);
        $this->assertTrue(Booking::find($waiting->id)->requires_approval);

        Sanctum::actingAs($t->manager->user);
        $this->getJson('/api/v1/organizations/alpha/appointments')->assertOk()
            ->assertJsonPath('awaiting_approval.0.reference', $waiting->reference);

        Sanctum::actingAs($t->employee->user);
        $this->getJson('/api/v1/organizations/alpha/appointments')->assertOk()->assertJsonCount(0, 'awaiting_approval');
    }

    public function test_the_day_is_refused_without_sign_in_from_another_business_and_for_a_malformed_date(): void
    {
        $alpha = $this->tenant('alpha');
        $beta = $this->tenant('beta');

        $this->getJson('/api/v1/organizations/alpha/appointments')->assertUnauthorized();

        Sanctum::actingAs($beta->owner->user);
        $this->getJson('/api/v1/organizations/alpha/appointments')->assertForbidden();

        Sanctum::actingAs($alpha->owner->user);
        $this->getJson('/api/v1/organizations/alpha/appointments?date=21.11.2026')->assertStatus(422)->assertJsonValidationErrors('date');
    }

    public function test_the_workspace_page_reaches_the_api_with_the_sign_in_session_alone(): void
    {
        $t = $this->tenant('alpha');

        $this->actingAs($t->employee->user)
            ->getJson('/api/v1/organizations/alpha/me/shifts', ['Referer' => 'http://localhost/staff/alpha'])
            ->assertOk();
    }
}
