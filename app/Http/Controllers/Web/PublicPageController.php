<?php

namespace App\Http\Controllers\Web;

use App\Domain\Booking\Models\Booking;
use App\Domain\Tenancy\IndustryTemplates;
use App\Domain\Tenancy\Models\Organization;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetLocale;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * Public pages. They render a shell and the page's script then talks to
 * /api/v1/public — the same API the Telegram Mini App uses — so no booking
 * or payment rule lives here.
 */
class PublicPageController extends Controller
{
    public function home(IndustryTemplates $templates): View
    {
        return view('home', ['industries' => $templates->catalogue(app()->getLocale())]);
    }

    /** Remember the visitor's language and return to the page they were on. */
    public function locale(string $locale): RedirectResponse
    {
        // Only ever back to a page of this site, never to an API address or another site.
        $previous = url()->previous(route('home'));
        $path = (string) parse_url($previous, PHP_URL_PATH);
        $safe = str_starts_with($previous, url('/')) && ! str_starts_with($path, '/api') && ! str_starts_with($path, '/locale');

        return redirect()->to($safe ? $previous : route('home'))->withCookie(cookie()->forever(SetLocale::COOKIE, $locale));
    }

    public function business(string $orgSlug): View
    {
        $organization = Organization::where('slug', $orgSlug)->firstOrFail();

        return view('business', ['organization' => $organization]);
    }

    /** The customer's own page for one booking. The unguessable reference in the link is what grants access. */
    public function booking(string $reference): View
    {
        $booking = Booking::with('organization')->where('reference', $reference)->firstOrFail();

        return view('booking', ['reference' => $booking->reference, 'organization' => $booking->organization]);
    }
}
