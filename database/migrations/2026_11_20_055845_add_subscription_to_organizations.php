<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            // What the business pays the platform: nothing ("free") or a monthly price ("paid").
            $table->string('billing_plan', 8)->default('free');
            $table->unsignedBigInteger('billing_price_minor')->default(0);
            // Last day covered by what the business has paid. Null on the free plan.
            $table->date('paid_until')->nullable();
        });

        Schema::create('subscription_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 3);
            $table->unsignedSmallInteger('months');
            $table->date('period_from');
            $table->date('period_to');
            $table->string('method', 16); // bank_transfer | cash | card | other
            $table->string('note')->nullable();
            $table->foreignId('recorded_by_user_id')->constrained('users');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_payments');
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn(['billing_plan', 'billing_price_minor', 'paid_until']);
        });
    }
};
