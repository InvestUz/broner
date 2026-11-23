<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One attempt by a business to pay its subscription online, through the platform's own provider account.
        Schema::create('subscription_invoices', function (Blueprint $table) {
            $table->id();
            $table->uuid('reference')->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 3);
            $table->unsignedSmallInteger('months');
            $table->string('state', 16)->default('pending'); // pending | paid | failed | canceled | expired
            $table->string('provider', 32);
            $table->string('provider_bill_id')->nullable()->index();
            $table->text('payment_url')->nullable(); // encrypted
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            // Set when the provider reports something that must not be applied automatically.
            $table->string('review_reason')->nullable();
            $table->foreignId('subscription_payment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('requested_by_user_id')->constrained('users');
            $table->timestamps();
            $table->index(['organization_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_invoices');
    }
};
