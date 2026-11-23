<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Append-only tables: updates and deletes are rejected by the database itself. */
    private const IMMUTABLE = ['ledger_entries', 'payment_state_transitions'];

    public function up(): void
    {
        Schema::create('payment_provider_accounts', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            // null = organization-wide account; set = branch-level cash desk.
            $table->foreignId('branch_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('provider', 32);
            $table->string('mode', 8)->default('live'); // live | test
            $table->text('credentials'); // encrypted JSON, never serialized
            $table->string('cash_desk_code')->nullable();
            $table->boolean('sign_requests')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['organization_id', 'provider', 'branch_id']);
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->uuid('reference')->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained();
            $table->foreignId('booking_id')->nullable()->constrained();
            $table->foreignId('customer_id')->nullable()->constrained();
            $table->foreignId('provider_account_id')->nullable()->constrained('payment_provider_accounts');
            $table->string('channel', 32);
            $table->string('provider', 32);
            $table->string('method', 24); // online | cash | card_terminal | bank_transfer
            $table->string('purpose', 16); // full | deposit | partial
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 3);
            $table->unsignedBigInteger('provider_fee_minor')->nullable(); // null = not yet reported
            $table->unsignedBigInteger('provider_net_minor')->nullable();
            $table->unsignedBigInteger('platform_fee_minor')->default(0);
            $table->unsignedBigInteger('refunded_minor')->default(0);
            $table->string('state', 24);
            $table->string('provider_state', 64)->nullable(); // original provider state, verbatim
            $table->string('provider_bill_id')->nullable();
            $table->string('provider_payment_id')->nullable();
            $table->text('payment_url')->nullable(); // encrypted
            $table->string('return_url')->nullable(); // kept so a retried bill request is byte-identical
            $table->string('idempotency_key', 128)->unique();
            $table->boolean('livemode')->nullable();
            $table->unsignedBigInteger('last_provider_sequence')->nullable();
            $table->boolean('requires_review')->default(false);
            $table->string('review_reason')->nullable();
            $table->string('failure_reason')->nullable();
            $table->unsignedInteger('bill_attempts')->default(0);
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('succeeded_at')->nullable();
            $table->timestamp('last_reconciled_at')->nullable();
            $table->timestamps();
            $table->unique(['provider', 'provider_bill_id']);
            $table->index(['organization_id', 'branch_id', 'state']);
            $table->index(['state', 'expires_at']);
        });

        Schema::create('payment_state_transitions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained();
            $table->foreignId('organization_id')->constrained();
            $table->string('from_state', 24)->nullable();
            $table->string('to_state', 24);
            $table->string('provider_state', 64)->nullable();
            $table->string('source', 24); // api | webhook | reconciliation | system | staff
            $table->string('source_reference')->nullable();
            $table->foreignId('actor_user_id')->nullable()->constrained('users');
            $table->json('meta')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('payment_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 32);
            $table->foreignId('provider_account_id')->constrained('payment_provider_accounts');
            $table->string('event_id');
            $table->string('delivery_id')->nullable();
            $table->string('type', 64);
            $table->json('payload');
            $table->string('status', 24); // processed | stale | unmatched | rejected_environment
            $table->foreignId('payment_id')->nullable()->constrained();
            $table->timestamp('received_at');
            $table->unique(['provider', 'event_id']);
        });

        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->uuid('transaction_id')->index();
            $table->foreignId('organization_id')->constrained();
            $table->foreignId('branch_id')->nullable()->constrained();
            $table->foreignId('payment_id')->nullable()->constrained();
            $table->string('type', 32);
            $table->string('account', 32);
            $table->unsignedBigInteger('debit_minor')->default(0);
            $table->unsignedBigInteger('credit_minor')->default(0);
            $table->string('currency', 3);
            $table->timestamp('created_at');
            $table->index(['organization_id', 'account']);
        });

        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->uuid('reference')->unique();
            $table->foreignId('organization_id')->constrained();
            $table->foreignId('payment_id')->constrained();
            $table->unsignedBigInteger('amount_minor');
            $table->string('status', 24); // manual_required | succeeded | failed
            $table->string('reason')->nullable();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users');
            $table->timestamps();
        });

        Schema::create('commissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->foreignId('membership_id')->constrained();
            $table->foreignId('booking_id')->constrained();
            $table->foreignId('payment_id')->unique()->constrained();
            $table->unsignedBigInteger('base_minor');
            $table->unsignedInteger('bps');
            $table->unsignedBigInteger('amount_minor');
            $table->timestamps();
        });

        Schema::create('reconciliation_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provider_account_id')->constrained('payment_provider_accounts');
            $table->unsignedInteger('checked')->default(0);
            $table->unsignedInteger('updated')->default(0);
            $table->json('unmatched')->nullable(); // provider transactions with no local payment
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
        });

        $this->protectImmutableTables();
    }

    private function protectImmutableTables(): void
    {
        $driver = DB::getDriverName();

        foreach (self::IMMUTABLE as $table) {
            if ($driver === 'sqlite') {
                foreach (['UPDATE', 'DELETE'] as $op) {
                    DB::unprepared("CREATE TRIGGER {$table}_no_".strtolower($op)." BEFORE {$op} ON {$table} BEGIN SELECT RAISE(ABORT, '{$table} is append-only'); END;");
                }
            } elseif ($driver === 'pgsql') {
                DB::unprepared("CREATE OR REPLACE FUNCTION forbid_mutation() RETURNS trigger AS $$ BEGIN RAISE EXCEPTION '% is append-only', TG_TABLE_NAME; END; $$ LANGUAGE plpgsql;");
                DB::unprepared("CREATE TRIGGER {$table}_append_only BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION forbid_mutation();");
            }
        }
    }

    public function down(): void
    {
        foreach (['reconciliation_runs', 'commissions', 'refunds', 'ledger_entries', 'payment_webhook_events', 'payment_state_transitions', 'payments', 'payment_provider_accounts'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
