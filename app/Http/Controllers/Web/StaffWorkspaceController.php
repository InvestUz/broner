<?php

namespace App\Http\Controllers\Web;

use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\Models\Organization;
use App\Domain\Tenancy\SubscriptionService;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Shell of the staff workspace. It only decides which organization the page
 * is for and what role to lay it out for; every figure and action goes
 * through /api/v1/organizations/{org}, which checks the membership again.
 */
class StaffWorkspaceController extends Controller
{
    /** Straight to the workspace when the person works in one organization, otherwise a chooser. */
    public function index(Request $request): View|RedirectResponse
    {
        $memberships = Membership::with('organization')->where('user_id', $request->user()->id)->where('is_active', true)->get();

        if ($memberships->isEmpty() && $request->user()->is_platform_admin) {
            return redirect()->route('platform');
        }
        if ($memberships->count() === 1 && ! $request->user()->is_platform_admin) {
            return redirect()->route('staff.workspace', $memberships->first()->organization->slug);
        }

        return view('staff.index', ['memberships' => $memberships]);
    }

    /** Super Admin shell. Ordinary accounts get the same "not found" as for any unknown page. */
    public function platform(Request $request): View
    {
        abort_unless($request->user()->is_platform_admin, 404);

        return view('platform');
    }

    public function show(Request $request, string $orgSlug): View
    {
        $organization = Organization::where('slug', $orgSlug)->first();
        $membership = $organization
            ? Membership::where('organization_id', $organization->id)->where('user_id', $request->user()->id)->where('is_active', true)->first()
            : null;

        // Same answer whether the organization is missing or the person is not in it.
        abort_if($membership === null, 404);

        return view('staff.workspace', [
            'organization' => $organization,
            'workspace' => [
                'org' => ['slug' => $organization->slug, 'name' => $organization->name, 'timezone' => $organization->timezone, 'currency' => $organization->currency],
                'role' => $membership->role->value,
                'membershipId' => $membership->id,
                'branchId' => $membership->branch_id,
                'userName' => $request->user()->name,
                'subscription' => app(SubscriptionService::class)->summary($organization),
            ],
        ]);
    }
}
