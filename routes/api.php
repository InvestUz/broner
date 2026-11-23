<?php

use App\Http\Controllers\Api\AdministrationApiController;
use App\Http\Controllers\Api\BookingApiController;
use App\Http\Controllers\Api\PlatformApiController;
use App\Http\Controllers\Api\StaffApiController;
use App\Http\Controllers\Api\WorkforceApiController;
use App\Http\Controllers\Webhooks\PaymentWebhookController;
use App\Http\Controllers\Webhooks\PlatformPaymentWebhookController;
use App\Http\Controllers\Webhooks\TelegramWebhookController;
use App\Http\Middleware\AuthenticateTelegramMiniApp;
use Illuminate\Support\Facades\Route;

/*
 * One API for every interface. The web frontend, the Telegram Mini App and the
 * bot all end up in the same domain services; see docs/architecture/channel-architecture.md.
 */

// Inbound provider traffic. Authenticated by signature / secret token, not by session.
Route::post('webhooks/payments/{provider}/{accountPublicId}', PaymentWebhookController::class)->whereUuid('accountPublicId');
Route::post('webhooks/telegram/{botPublicId}', TelegramWebhookController::class)->whereUuid('botPublicId');
// The platform's own provider account: subscription payments from businesses.
Route::post('webhooks/platform-payments', PlatformPaymentWebhookController::class);

Route::prefix('v1')->group(function () {
    // Channel: web. Public booking for a business profile.
    Route::middleware('throttle:60,1')->group(function () {
        Route::get('public/{orgSlug}/catalog', [BookingApiController::class, 'catalog']);
        Route::get('public/{orgSlug}/slots', [BookingApiController::class, 'slots']);
        Route::post('public/{orgSlug}/bookings', [BookingApiController::class, 'store']);
        Route::get('public/bookings/{reference}', [BookingApiController::class, 'show'])->whereUuid('reference');
        Route::post('public/bookings/{reference}/cancel', [BookingApiController::class, 'cancel'])->whereUuid('reference');
        Route::post('public/bookings/{reference}/reschedule', [BookingApiController::class, 'reschedule'])->whereUuid('reference');
        Route::post('public/bookings/{reference}/payments', [BookingApiController::class, 'pay'])->whereUuid('reference');
        Route::get('public/payments/{reference}', [BookingApiController::class, 'paymentStatus'])->whereUuid('reference');
        Route::post('public/bookings/{reference}/feedback', [BookingApiController::class, 'feedback'])->whereUuid('reference');
    });

    // Channel: telegram_mini_app. Same actions, identity from verified initData.
    Route::prefix('tma/{botPublicId}')->whereUuid('botPublicId')->middleware(['throttle:60,1', AuthenticateTelegramMiniApp::class])->group(function () {
        Route::get('{orgSlug}/catalog', [BookingApiController::class, 'catalog']);
        Route::get('{orgSlug}/slots', [BookingApiController::class, 'slots']);
        Route::post('{orgSlug}/bookings', [BookingApiController::class, 'store']);
        Route::post('bookings/{reference}/payments', [BookingApiController::class, 'pay'])->whereUuid('reference');
    });

    // Super Admin: platform operators only (users.is_platform_admin).
    Route::prefix('platform')->middleware('auth:sanctum')->group(function () {
        Route::get('/', [PlatformApiController::class, 'show']);
        Route::post('organizations', [PlatformApiController::class, 'storeOrganization']);
        Route::patch('organizations/{organizationId}', [PlatformApiController::class, 'updateOrganization'])->whereNumber('organizationId');
        Route::post('organizations/{organizationId}/owner-password', [PlatformApiController::class, 'resetOwnerPassword'])->whereNumber('organizationId');
        Route::post('organizations/{organizationId}/subscription-payments', [PlatformApiController::class, 'storeSubscriptionPayment'])->whereNumber('organizationId');
        Route::post('bots', [PlatformApiController::class, 'storeBot']);
        Route::patch('bots/{botPublicId}', [PlatformApiController::class, 'updateBot'])->whereUuid('botPublicId');
        Route::post('bots/{botPublicId}/connect', [PlatformApiController::class, 'connectBot'])->whereUuid('botPublicId');
    });

    // Staff (employee workspace, manager dashboard, organization administration).
    Route::prefix('organizations/{orgSlug}')->middleware('auth:sanctum')->group(function () {
        Route::post('bookings/{bookingReference}/offline-payments', [StaffApiController::class, 'recordOfflinePayment'])->whereUuid('bookingReference');
        Route::post('payments/{paymentReference}/refunds', [StaffApiController::class, 'refund'])->whereUuid('paymentReference');
        Route::post('payments/{paymentReference}/reconcile', [StaffApiController::class, 'reconcile'])->whereUuid('paymentReference');
        Route::get('refunds-due', [StaffApiController::class, 'refundsDue']);
        Route::get('reports/channels', [StaffApiController::class, 'channelReport']);
        Route::get('reports/branch-payments', [StaffApiController::class, 'branchPaymentReport']);
        Route::post('telegram/link-tokens', [StaffApiController::class, 'issueTelegramLinkToken']);
        Route::delete('telegram/link', [StaffApiController::class, 'revokeTelegramLink']);

        // Workforce: schedule, attendance, tasks, approvals, KPI.
        Route::post('shifts', [WorkforceApiController::class, 'scheduleShift']);
        Route::get('me/shifts', [WorkforceApiController::class, 'myShifts']);
        Route::post('attendance/check-in', [WorkforceApiController::class, 'checkIn']);
        Route::post('attendance/check-out', [WorkforceApiController::class, 'checkOut']);
        Route::get('attendance/today', [WorkforceApiController::class, 'attendanceToday']);
        Route::get('tasks', [WorkforceApiController::class, 'tasks']);
        Route::post('tasks', [WorkforceApiController::class, 'assignTask']);
        Route::post('tasks/{taskId}/status', [WorkforceApiController::class, 'setTaskStatus'])->whereNumber('taskId');
        Route::post('tasks/{taskId}/reports', [WorkforceApiController::class, 'reportOnTask'])->whereNumber('taskId');
        Route::get('appointments', [WorkforceApiController::class, 'appointments']);
        Route::post('bookings', [WorkforceApiController::class, 'storeBooking']);
        Route::post('bookings/{bookingReference}/cancel', [WorkforceApiController::class, 'cancelBooking'])->whereUuid('bookingReference');
        Route::post('bookings/{bookingReference}/reschedule', [WorkforceApiController::class, 'rescheduleBooking'])->whereUuid('bookingReference');
        Route::post('bookings/{bookingReference}/decision', [WorkforceApiController::class, 'decideBooking'])->whereUuid('bookingReference');
        Route::post('bookings/{bookingReference}/complete', [WorkforceApiController::class, 'completeBooking'])->whereUuid('bookingReference');
        Route::get('me/kpi', [WorkforceApiController::class, 'myKpi']);
        Route::get('reports/team', [WorkforceApiController::class, 'teamKpi']);

        // Organization administration. Owners only.
        Route::prefix('admin')->group(function () {
            Route::get('/', [AdministrationApiController::class, 'show']);
            Route::patch('organization', [AdministrationApiController::class, 'updateOrganization']);
            Route::post('subscription/checkout', [AdministrationApiController::class, 'subscriptionCheckout']);
            Route::post('template', [AdministrationApiController::class, 'applyTemplate']);
            Route::post('branches', [AdministrationApiController::class, 'storeBranch']);
            Route::patch('branches/{branchId}', [AdministrationApiController::class, 'updateBranch'])->whereNumber('branchId');
            Route::post('services', [AdministrationApiController::class, 'storeService']);
            Route::patch('services/{serviceId}', [AdministrationApiController::class, 'updateService'])->whereNumber('serviceId');
            Route::post('staff', [AdministrationApiController::class, 'storeStaff']);
            Route::patch('staff/{membershipId}', [AdministrationApiController::class, 'updateStaff'])->whereNumber('membershipId');
            Route::post('staff/{membershipId}/password', [AdministrationApiController::class, 'resetStaffPassword'])->whereNumber('membershipId');
            Route::post('payment-accounts', [AdministrationApiController::class, 'storePaymentAccount']);
            Route::patch('payment-accounts/{accountPublicId}', [AdministrationApiController::class, 'updatePaymentAccount'])->whereUuid('accountPublicId');
            Route::put('notifications', [AdministrationApiController::class, 'updateNotification']);
        });
    });
});
