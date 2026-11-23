<?php

namespace App\Domain\Notifications;

enum NotificationEvent: string
{
    case BookingCreated = 'booking_created';
    case BookingConfirmed = 'booking_confirmed';
    case BookingReminder = 'booking_reminder';
    case BookingCancelled = 'booking_cancelled';
    case PaymentSucceeded = 'payment_succeeded';
    case PaymentFailed = 'payment_failed';
    case DailyReportGenerated = 'daily_report_generated';
    case BookingApprovalRequested = 'booking_approval_requested';
    case BookingCompleted = 'booking_completed';
    // Raised by the workforce module (AttendanceService, TaskService).
    case EmployeeLateArrival = 'employee_late_arrival';
    case TaskAssigned = 'task_assigned';
    case TaskOverdue = 'task_overdue';
}
