<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('membership_id')->constrained()->cascadeOnDelete();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->timestamp('late_notified_at')->nullable();
            $table->timestamps();
            $table->index(['membership_id', 'starts_at']);
            $table->index(['organization_id', 'branch_id', 'starts_at']);
        });

        Schema::create('attendance_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('membership_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shift_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('checked_in_at');
            $table->timestamp('checked_out_at')->nullable();
            $table->unsignedInteger('late_minutes')->default(0);
            $table->string('channel', 32);
            $table->timestamps();
            $table->index(['membership_id', 'checked_in_at']);
        });

        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('assignee_membership_id')->constrained('memberships')->cascadeOnDelete();
            $table->foreignId('created_by_membership_id')->constrained('memberships');
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('status', 16)->default('assigned'); // assigned | in_progress | done | cancelled
            $table->timestamp('due_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('overdue_notified_at')->nullable();
            $table->timestamps();
            $table->index(['assignee_membership_id', 'status']);
            $table->index(['status', 'due_at']);
        });

        Schema::create('task_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('task_id')->constrained()->cascadeOnDelete();
            $table->foreignId('membership_id')->constrained()->cascadeOnDelete();
            $table->text('text')->nullable();
            $table->string('telegram_file_id')->nullable(); // photo reference; the file stays with Telegram
            $table->string('channel', 32);
            $table->timestamps();
        });

        Schema::create('feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained();
            $table->foreignId('employee_membership_id')->nullable()->constrained('memberships')->nullOnDelete();
            $table->unsignedTinyInteger('rating'); // 1–5
            $table->text('comment')->nullable();
            $table->string('channel', 32);
            $table->timestamps();
        });

        Schema::table('organizations', function (Blueprint $table) {
            // When on, bookings that need no deposit wait for a manager instead of confirming themselves.
            $table->boolean('require_booking_approval')->default(false);
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->boolean('requires_approval')->default(false);
            $table->foreignId('decided_by_membership_id')->nullable()->constrained('memberships');
            $table->timestamp('completed_at')->nullable();
        });

        Schema::table('notification_deliveries', function (Blueprint $table) {
            $table->json('keyboard')->nullable(); // inline buttons for the Telegram channel
        });
    }

    public function down(): void
    {
        Schema::table('notification_deliveries', fn (Blueprint $table) => $table->dropColumn('keyboard'));
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('decided_by_membership_id');
            $table->dropColumn(['requires_approval', 'completed_at']);
        });
        Schema::table('organizations', fn (Blueprint $table) => $table->dropColumn('require_booking_approval'));
        foreach (['feedback', 'task_reports', 'tasks', 'attendance_records', 'shifts'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
