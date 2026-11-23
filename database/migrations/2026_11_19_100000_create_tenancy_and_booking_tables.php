<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('timezone')->default('Asia/Tashkent');
            $table->string('default_locale', 8)->default('uz');
            $table->string('currency', 3)->default('UZS');
            // Platform fee in basis points. 0 until a commercial rate is agreed.
            $table->unsignedInteger('platform_fee_bps')->default(0);
            $table->timestamps();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('address')->nullable();
            $table->string('opens_at', 5)->default('09:00');
            $table->string('closes_at', 5)->default('18:00');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('role', 16); // owner | manager | employee
            $table->unsignedInteger('commission_bps')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['organization_id', 'user_id']);
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('phone', 32)->nullable();
            $table->string('email')->nullable();
            $table->string('locale', 8)->nullable();
            $table->unsignedBigInteger('telegram_user_id')->nullable();
            $table->unsignedBigInteger('telegram_bot_id')->nullable();
            $table->timestamp('telegram_revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'telegram_user_id']);
            $table->index(['organization_id', 'phone']);
        });

        Schema::create('services', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->unsignedInteger('duration_minutes');
            $table->unsignedBigInteger('price_minor');
            $table->unsignedBigInteger('deposit_minor')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->uuid('reference')->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained();
            $table->foreignId('customer_id')->constrained();
            $table->foreignId('employee_membership_id')->nullable()->constrained('memberships');
            $table->foreignId('service_id')->constrained();
            $table->string('channel', 32);
            $table->string('status', 16);
            $table->string('payment_status', 24)->default('unpaid');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->unsignedBigInteger('price_minor');
            $table->unsignedBigInteger('discount_minor')->default(0);
            $table->unsignedBigInteger('total_minor');
            $table->unsignedBigInteger('deposit_minor')->default(0);
            $table->unsignedBigInteger('paid_minor')->default(0);
            $table->unsignedBigInteger('refunded_minor')->default(0);
            $table->string('currency', 3)->default('UZS');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('reminder_sent_at')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'branch_id', 'starts_at']);
            $table->index(['employee_membership_id', 'starts_at']);
            $table->index(['organization_id', 'channel', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach (['bookings', 'services', 'customers', 'memberships', 'branches', 'organizations'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
