<?php

// Built-in notification templates. Tenants override them per event, channel and locale.
// Placeholders: :service :time :customer :branch :total :amount :reference :employee :task :summary
return [
    'booking_created' => ['subject' => 'New booking', 'body' => 'Booking received: :service on :time at :branch. Total: :total. Details: :link'],
    'booking_confirmed' => ['subject' => 'Booking confirmed', 'body' => 'Confirmed: :service on :time at :branch. Details: :link'],
    'booking_reminder' => ['subject' => 'Booking reminder', 'body' => 'Reminder: :service on :time at :branch. Details: :link'],
    'booking_cancelled' => ['subject' => 'Booking cancelled', 'body' => 'Cancelled: :service on :time at :branch.'],
    'payment_succeeded' => ['subject' => 'Payment received', 'body' => 'Payment of :amount for :service received. Reference: :reference.'],
    'payment_failed' => ['subject' => 'Payment failed', 'body' => 'Payment of :amount for :service did not go through. You can try again.'],
    'daily_report_generated' => ['subject' => 'Daily report', 'body' => "Daily report\n:summary"],
    'employee_late_arrival' => ['subject' => 'Late arrival', 'body' => ':employee has not checked in at :branch (shift started :time).'],
    'task_assigned' => ['subject' => 'New task', 'body' => 'You have a new task: :task.'],
    'task_overdue' => ['subject' => 'Task overdue', 'body' => 'Task overdue: :task.'],
    'booking_approval_requested' => ['subject' => 'Booking needs approval', 'body' => 'Approval needed: :service on :time at :branch, customer :customer.'],
    'booking_completed' => ['subject' => 'How was your visit?', 'body' => 'Thank you for visiting :branch. How would you rate :service?'],
];
