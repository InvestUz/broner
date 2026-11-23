<?php

return [
    'booking_created' => ['subject' => 'Новая запись', 'body' => 'Запись принята: :service, :time, :branch. Сумма: :total. Подробнее: :link'],
    'booking_confirmed' => ['subject' => 'Запись подтверждена', 'body' => 'Подтверждено: :service, :time, :branch. Подробнее: :link'],
    'booking_reminder' => ['subject' => 'Напоминание о записи', 'body' => 'Напоминание: :service, :time, :branch. Подробнее: :link'],
    'booking_cancelled' => ['subject' => 'Запись отменена', 'body' => 'Отменено: :service, :time, :branch.'],
    'payment_succeeded' => ['subject' => 'Оплата получена', 'body' => 'Оплата :amount за «:service» получена. Номер: :reference.'],
    'payment_failed' => ['subject' => 'Оплата не прошла', 'body' => 'Оплата :amount за «:service» не прошла. Можно попробовать ещё раз.'],
    'daily_report_generated' => ['subject' => 'Ежедневный отчёт', 'body' => "Ежедневный отчёт\n:summary"],
    'employee_late_arrival' => ['subject' => 'Опоздание', 'body' => ':employee не отметился в филиале :branch.'],
    'task_assigned' => ['subject' => 'Новая задача', 'body' => 'Вам назначена задача: :task.'],
    'task_overdue' => ['subject' => 'Задача просрочена', 'body' => 'Просрочена задача: :task.'],
    'booking_approval_requested' => ['subject' => 'Запись ждёт подтверждения', 'body' => 'Нужно подтверждение: :service, :time, :branch, клиент :customer.'],
    'booking_completed' => ['subject' => 'Как прошёл визит?', 'body' => 'Спасибо, что посетили :branch. Оцените, пожалуйста, услугу «:service».'],
];
