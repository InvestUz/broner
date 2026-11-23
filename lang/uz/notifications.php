<?php

return [
    'booking_created' => ['subject' => 'Yangi bron', 'body' => 'Bron qabul qilindi: :service, :time, :branch. Summa: :total. Batafsil: :link'],
    'booking_confirmed' => ['subject' => 'Bron tasdiqlandi', 'body' => 'Tasdiqlandi: :service, :time, :branch. Batafsil: :link'],
    'booking_reminder' => ['subject' => 'Bron eslatmasi', 'body' => 'Eslatma: :service, :time, :branch. Batafsil: :link'],
    'booking_cancelled' => ['subject' => 'Bron bekor qilindi', 'body' => 'Bekor qilindi: :service, :time, :branch.'],
    'payment_succeeded' => ['subject' => 'To‘lov qabul qilindi', 'body' => ':service uchun :amount to‘lov qabul qilindi. Raqam: :reference.'],
    'payment_failed' => ['subject' => 'To‘lov amalga oshmadi', 'body' => ':service uchun :amount to‘lov amalga oshmadi. Qayta urinib ko‘rishingiz mumkin.'],
    'daily_report_generated' => ['subject' => 'Kunlik hisobot', 'body' => "Kunlik hisobot\n:summary"],
    'employee_late_arrival' => ['subject' => 'Kechikish', 'body' => ':employee :branch filialida ishga kelganini belgilamadi.'],
    'task_assigned' => ['subject' => 'Yangi vazifa', 'body' => 'Sizga yangi vazifa berildi: :task.'],
    'task_overdue' => ['subject' => 'Vazifa muddati o‘tdi', 'body' => 'Vazifa muddati o‘tdi: :task.'],
    'booking_approval_requested' => ['subject' => 'Bron tasdiqlanishi kerak', 'body' => 'Tasdiqlash kerak: :service, :time, :branch, mijoz :customer.'],
    'booking_completed' => ['subject' => 'Tashrifingiz qanday o‘tdi?', 'body' => ':branch ga tashrifingiz uchun rahmat. :service xizmatini baholang.'],
];
