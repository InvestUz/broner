<?php

namespace Tests\Feature;

use App\Domain\Booking\Models\Service;
use App\Domain\Tenancy\Models\Branch;
use App\Domain\Tenancy\Models\Organization;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

/** Starting a business from an industry template: on opening, from Admin, and on the home page. */
class IndustryTemplateTest extends IntegrationTestCase
{
    public function test_a_business_opened_with_a_template_can_take_bookings_straight_away(): void
    {
        $operator = User::factory()->create();
        $operator->forceFill(['is_platform_admin' => true])->save();
        Sanctum::actingAs($operator);

        $this->postJson('/api/v1/platform/organizations', [
            'name' => 'Nur Dental', 'slug' => 'nur-dental', 'owner_name' => 'Nodir', 'owner_email' => 'nodir@example.test',
            'timezone' => 'Asia/Tashkent', 'default_locale' => 'ru', 'industry' => 'dental',
        ])->assertCreated();

        $org = Organization::where('slug', 'nur-dental')->sole();
        $this->assertSame('dental', $org->industry);
        $branch = Branch::where('organization_id', $org->id)->sole();
        $this->assertSame(['Основной филиал', '09:00', '19:00'], [$branch->name, $branch->opens_at, $branch->closes_at]);
        $this->assertSame(['Осмотр и консультация', 'Чистка зубов', 'Пломба', 'Отбеливание зубов'],
            Service::where('organization_id', $org->id)->orderBy('id')->pluck('name')->all()); // in the business's language
        $this->assertSame(40_000_000, Service::where('organization_id', $org->id)->where('name', 'Чистка зубов')->value('price_minor'));

        $this->getJson('/api/v1/public/nur-dental/catalog')->assertOk()->assertJsonCount(4, 'services')->assertJsonCount(1, 'branches');

        $this->postJson('/api/v1/platform/organizations', ['slug' => 'x-y', 'industry' => 'casino'] + [
            'name' => 'X', 'owner_name' => 'X', 'owner_email' => 'x@example.test', 'timezone' => 'Asia/Tashkent', 'default_locale' => 'uz',
        ])->assertJsonValidationErrors('industry');
    }

    public function test_an_owner_adds_only_the_missing_services_and_nothing_they_have_changes(): void
    {
        $t = $this->tenant('alpha'); // English; already has a place and a 60-minute "Haircut" at 150 000
        Sanctum::actingAs($t->owner->user);

        // The preview names services as they will be created, in the business's language, whatever the page language.
        $this->withCookie('locale', 'ru')->getJson('/api/v1/organizations/alpha/admin')->assertOk()
            ->assertJsonCount(8, 'industries')
            ->assertJsonPath('industries.0.services.0.name', 'Haircut');

        $this->postJson('/api/v1/organizations/alpha/admin/template', ['industry' => 'barbershop'])->assertOk()
            ->assertJsonPath('services_added', 3)
            ->assertJsonPath('branches_added', 0);
        $this->assertSame([60, 15_000_000], [$t->service->refresh()->duration_minutes, $t->service->price_minor]);
        $this->assertSame(1, Branch::where('organization_id', $t->org->id)->count());

        $this->postJson('/api/v1/organizations/alpha/admin/template', ['industry' => 'barbershop'])->assertOk()
            ->assertJsonPath('services_added', 0);
        $this->assertSame(4, Service::where('organization_id', $t->org->id)->count());
    }

    public function test_only_the_owner_applies_a_template(): void
    {
        $t = $this->tenant('alpha');
        $beta = $this->tenant('beta');

        Sanctum::actingAs($t->manager->user);
        $this->postJson('/api/v1/organizations/alpha/admin/template', ['industry' => 'spa'])->assertForbidden();
        Sanctum::actingAs($beta->owner->user);
        $this->postJson('/api/v1/organizations/alpha/admin/template', ['industry' => 'spa'])->assertForbidden();

        $this->assertSame(1, Service::where('organization_id', $t->org->id)->count());
    }

    public function test_the_home_page_shows_the_templates_in_the_visitors_language(): void
    {
        $this->withoutVite();

        $this->withCookie('locale', 'uz')->get('/')->assertOk()
            ->assertSee('Sohangiz uchun tayyor shablonlar')->assertSee('Sartaroshxona')->assertSee('Stomatologiya');
        $this->withCookie('locale', 'ru')->get('/')->assertSee('Барбершоп')->assertSee('Автосервис и мойка');
    }
}
