<?php

namespace Database\Seeders;

use App\Domain\Booking\Models\Service;
use App\Domain\Payments\Models\PaymentProviderAccount;
use App\Domain\Tenancy\Models\Branch;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\Models\Organization;
use App\Domain\Tenancy\Role;
use App\Domain\Workforce\Models\Shift;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * A small business to click through locally: /b/demo to book, /staff/login
 * to sign in as owner@demo.test, manager@demo.test or dilnoza@demo.test
 * (password "password"), or as the platform operator set by DEMO_ADMIN_EMAIL and
 * DEMO_ADMIN_PASSWORD in .env. Local development only; safe to run twice.
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('The demo business is not seeded in production.');

            return;
        }

        $org = Organization::firstOrCreate(['slug' => 'demo'], ['name' => 'Atlas Barbers', 'default_locale' => 'en']);
        $centre = Branch::firstOrCreate(['organization_id' => $org->id, 'name' => 'Amir Temur'], ['address' => 'Amir Temur ko‘chasi 12', 'opens_at' => '09:00', 'closes_at' => '20:00']);
        $chilonzor = Branch::firstOrCreate(['organization_id' => $org->id, 'name' => 'Chilonzor'], ['address' => 'Chilonzor 7-mavze', 'opens_at' => '10:00', 'closes_at' => '19:00']);

        foreach ([['Haircut', 45, 12_000_000, 0], ['Haircut and beard', 75, 18_000_000, 5_000_000], ['Beard trim', 30, 7_000_000, 0]] as [$name, $minutes, $price, $deposit]) {
            Service::firstOrCreate(['organization_id' => $org->id, 'name' => $name], ['duration_minutes' => $minutes, 'price_minor' => $price, 'deposit_minor' => $deposit]);
        }

        $this->member($org, 'Sardor Karimov', 'owner@demo.test', Role::Owner);
        // The operator's password lives in .env, never in the repository.
        User::firstOrCreate(
            ['email' => env('DEMO_ADMIN_EMAIL', 'admin@demo.test')],
            ['name' => 'Platform Admin', 'password' => env('DEMO_ADMIN_PASSWORD') ?: Str::password(16)],
        )
            ->forceFill(['is_platform_admin' => true])->save();
        $this->member($org, 'Malika Yusupova', 'manager@demo.test', Role::Manager, $centre);
        $employees = [
            $this->member($org, 'Dilnoza Rashidova', 'dilnoza@demo.test', Role::Employee, $centre, 1000),
            $this->member($org, 'Jasur Aliyev', 'jasur@demo.test', Role::Employee, $centre, 1000),
            $this->member($org, 'Timur Nazarov', 'timur@demo.test', Role::Employee, $chilonzor, 1200),
        ];

        // Today's shifts, so the attendance and check-in screens have something to show.
        $today = CarbonImmutable::now($org->timezone)->startOfDay();
        foreach ($employees as $employee) {
            Shift::firstOrCreate(
                ['organization_id' => $org->id, 'membership_id' => $employee->id, 'starts_at' => $today->setTime(9, 0)->utc()],
                ['branch_id' => $employee->branch_id, 'ends_at' => $today->setTime(18, 0)->utc()],
            );
        }

        // The built-in fake provider, so "Pay" leads somewhere without real credentials.
        PaymentProviderAccount::firstOrCreate(
            ['organization_id' => $org->id, 'provider' => 'fake'],
            ['mode' => 'test', 'credentials' => ['webhook_secret' => 'demo_secret']],
        );
    }

    private function member(Organization $org, string $name, string $email, Role $role, ?Branch $branch = null, int $commissionBps = 0): Membership
    {
        $user = User::firstOrCreate(['email' => $email], ['name' => $name, 'password' => 'password']);

        return Membership::firstOrCreate(
            ['organization_id' => $org->id, 'user_id' => $user->id],
            ['branch_id' => $branch?->id, 'role' => $role, 'commission_bps' => $commissionBps],
        );
    }
}
