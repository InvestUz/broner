<?php

namespace App\Domain\Tenancy;

use App\Domain\Shared\DomainException;
use App\Domain\Tenancy\Models\Organization;
use Illuminate\Support\Facades\DB;

/** Opening a new business on the platform: the organization and its first owner, together or not at all. */
class OrganizationService
{
    /** Slugs that would collide with the website's own addresses under /staff. */
    public const RESERVED_SLUGS = ['login', 'logout', 'password', 'admin', 'platform', 'api'];

    public function __construct(private readonly StaffService $staff, private readonly IndustryTemplates $templates) {}

    /**
     * @return array{organization: Organization, temporary_password: string|null} the password is null when the owner already had an account
     */
    public function open(string $name, string $slug, string $ownerName, string $ownerEmail, string $timezone = 'Asia/Tashkent', string $locale = 'uz', ?string $industry = null): array
    {
        if (in_array($slug, self::RESERVED_SLUGS, true) || Organization::where('slug', $slug)->exists()) {
            throw new DomainException('organization.slug_taken', 'This short name is already in use. Choose another.');
        }

        return DB::transaction(function () use ($name, $slug, $ownerName, $ownerEmail, $timezone, $locale, $industry) {
            $organization = Organization::create(['name' => $name, 'slug' => $slug, 'timezone' => $timezone, 'default_locale' => $locale]);
            $owner = $this->staff->add($organization, $ownerName, $ownerEmail, Role::Owner, null);
            if ($industry !== null) {
                $this->templates->apply($organization, $industry);
            }

            return ['organization' => $organization, 'temporary_password' => $owner['temporary_password']];
        });
    }
}
