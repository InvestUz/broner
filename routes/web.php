<?php

use App\Http\Controllers\Web\PublicPageController;
use App\Http\Controllers\Web\StaffSessionController;
use App\Http\Controllers\Web\StaffWorkspaceController;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;

/*
 * Pages only. Each one is a shell whose script calls routes/api.php, so the
 * website goes through the same services as the Telegram bot and Mini App.
 */

Route::get('/', [PublicPageController::class, 'home'])->name('home');
Route::get('locale/{locale}', [PublicPageController::class, 'locale'])->whereIn('locale', SetLocale::SUPPORTED)->name('locale');

// Channel: web. Public business profile with booking, and the customer's page for one booking.
Route::get('b/{orgSlug}', [PublicPageController::class, 'business'])->name('business');
Route::get('booking/{reference}', [PublicPageController::class, 'booking'])->whereUuid('reference')->name('booking');

Route::middleware('guest')->group(function () {
    Route::get('staff/login', [StaffSessionController::class, 'create'])->name('staff.login');
    Route::post('staff/login', [StaffSessionController::class, 'store']);
});

Route::middleware('auth')->group(function () {
    Route::post('staff/logout', [StaffSessionController::class, 'destroy'])->name('staff.logout');
    Route::get('staff/password', [StaffSessionController::class, 'editPassword'])->name('staff.password');
    Route::put('staff/password', [StaffSessionController::class, 'updatePassword']);
    Route::get('platform', [StaffWorkspaceController::class, 'platform'])->name('platform');
    Route::get('staff', [StaffWorkspaceController::class, 'index'])->name('staff.index');
    Route::get('staff/{orgSlug}', [StaffWorkspaceController::class, 'show'])->name('staff.workspace');
});

// Unknown addresses go through the same middleware as real pages, so the "not found" page is in the visitor's language.
Route::fallback(fn () => response()->view('errors.404', [], 404));
