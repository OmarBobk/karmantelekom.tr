<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customer repair fee collection at handover: direct costs on the job, one payment per repair,
 * cash intakes/movements for repair cash, and terminal-start/approval rows for card.
 */
return new class extends Migration
{
    /**
     * Prior cash-movement source rules (transfers migration), extended with repair_cash.
     */
    private const MOVEMENT_SOURCES = "(direction = 'in' and cash_intake_id is not null and cash_payout_id is null and expense_id is null and supplier_cash_payout_id is null and supplier_payment_id is null and ((type = 'sale_cash' and sale_payment_id is not null and customer_payment_id is null and customer_repair_payment_id is null) or (type = 'customer_payment_cash' and customer_payment_id is not null and sale_payment_id is null and customer_repair_payment_id is null) or (type = 'repair_cash' and customer_repair_payment_id is not null and sale_payment_id is null and customer_payment_id is null))) or (direction = 'out' and type = 'expense_cash' and cash_payout_id is not null and expense_id is not null and cash_intake_id is null and sale_payment_id is null and customer_payment_id is null and customer_repair_payment_id is null and supplier_cash_payout_id is null and supplier_payment_id is null) or (direction = 'out' and type = 'supplier_payment_cash' and supplier_cash_payout_id is not null and supplier_payment_id is not null and cash_intake_id is null and sale_payment_id is null and customer_payment_id is null and customer_repair_payment_id is null and cash_payout_id is null and expense_id is null)";

    private const PRIOR_MOVEMENT_SOURCES = "(direction = 'in' and cash_intake_id is not null and cash_payout_id is null and expense_id is null and supplier_cash_payout_id is null and supplier_payment_id is null and ((type = 'sale_cash' and sale_payment_id is not null and customer_payment_id is null) or (type = 'customer_payment_cash' and customer_payment_id is not null and sale_payment_id is null))) or (direction = 'out' and type = 'expense_cash' and cash_payout_id is not null and expense_id is not null and cash_intake_id is null and sale_payment_id is null and customer_payment_id is null and supplier_cash_payout_id is null and supplier_payment_id is null) or (direction = 'out' and type = 'supplier_payment_cash' and supplier_cash_payout_id is not null and supplier_payment_id is not null and cash_intake_id is null and sale_payment_id is null and customer_payment_id is null and cash_payout_id is null and expense_id is null)";

    public function up(): void
    {
        Schema::table('customer_repairs', function (Blueprint $table) {
            $table->decimal('parts_cost', 15, 2)->nullable()->after('estimated_amount');
            $table->decimal('technician_cost', 15, 2)->nullable()->after('parts_cost');
            $table->string('terminal_payment_key', 64)->nullable()->after('closed_at');
            $table->string('terminal_payment_request_key', 64)->nullable()->after('terminal_payment_key');
            $table->string('terminal_payment_cleared_key', 64)->nullable()->after('terminal_payment_request_key');
            $table->foreignId('terminal_payment_terminal_id')->nullable()->after('terminal_payment_cleared_key')->constrained('card_terminals')->restrictOnDelete();
            $table->decimal('terminal_payment_amount', 15, 2)->nullable()->after('terminal_payment_terminal_id');
            $table->foreignId('terminal_payment_started_by')->nullable()->after('terminal_payment_amount')->constrained('users')->restrictOnDelete();
            $table->timestamp('terminal_payment_started_at')->nullable()->after('terminal_payment_started_by');
        });

        Schema::create('customer_repair_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_repair_id')->unique()->constrained()->restrictOnDelete();
            $table->string('currency', 3);
            $table->decimal('amount', 15, 2);
            $table->string('method', 16);
            $table->foreignId('card_terminal_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('terminal_reference', 40)->nullable();
            $table->foreignId('cash_intake_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('received_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('received_at')->useCurrent();
            $table->string('request_key', 64)->unique();
            $table->char('request_fingerprint', 64);
            $table->timestamps();

            $table->index(['store_id', 'received_at']);
            $table->index(['store_id', 'method', 'terminal_reference'], 'repair_payments_method_ref_index');
        });

        Schema::create('customer_repair_card_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_repair_id')->unique()->constrained()->restrictOnDelete();
            $table->string('terminal_payment_key', 64);
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('card_terminal_id')->constrained()->restrictOnDelete();
            $table->string('reference', 40);
            $table->string('currency', 3);
            $table->decimal('amount', 15, 2);
            $table->string('status', 16);
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('recorded_at')->useCurrent();
            $table->timestamps();

            $table->unique(['card_terminal_id', 'reference']);
        });

        Schema::table('cash_intakes', function (Blueprint $table) {
            $table->foreignId('customer_repair_id')->nullable()->after('customer_id')->constrained()->restrictOnDelete();
        });

        Schema::table('cash_movements', function (Blueprint $table) {
            $table->foreignId('customer_repair_payment_id')->nullable()->unique()->after('customer_payment_id')->constrained()->restrictOnDelete();
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('alter table cash_intakes drop constraint cash_intakes_state_check');
            DB::statement("alter table cash_intakes add constraint cash_intakes_state_check check (amount > 0 and ((source_type = 'sale' and checkout_attempt_id is not null and customer_id is null and customer_repair_id is null) or (source_type = 'customer_payment' and customer_id is not null and checkout_attempt_id is null and customer_repair_id is null) or (source_type = 'customer_repair' and customer_repair_id is not null and checkout_attempt_id is null and customer_id is null)) and ((status = 'pending' and pending_source is not null) or (status = 'completed' and pending_source is null and completed_at is not null) or (status = 'released' and pending_source is null and released_by is not null and release_note is not null)))");

            DB::statement('alter table cash_movements drop constraint cash_movements_source_check');
            DB::statement('alter table cash_movements add constraint cash_movements_source_check check (amount > 0 and ((cashbox_transfer_id is null and ('.self::MOVEMENT_SOURCES.")) or (cashbox_transfer_id is not null and ((type = 'cash_deposit' and direction = 'in') or (type = 'cash_withdrawal' and direction = 'out')) and cash_intake_id is null and sale_payment_id is null and customer_payment_id is null and customer_repair_payment_id is null and cash_payout_id is null and expense_id is null and supplier_cash_payout_id is null and supplier_payment_id is null)))");

            DB::statement("alter table customer_repair_payments add constraint customer_repair_payments_state_check check (amount > 0 and currency = 'TRY' and method in ('cash', 'card') and ((method = 'cash' and card_terminal_id is null and terminal_reference is null) or (method = 'card' and card_terminal_id is not null and terminal_reference is not null and cash_intake_id is null)))");
            DB::statement("alter table customer_repair_card_approvals add constraint customer_repair_card_approvals_state_check check (amount > 0 and currency = 'TRY' and status = 'approved')");
            DB::statement('alter table customer_repairs drop constraint customer_repairs_status_check');
            DB::statement("alter table customer_repairs add constraint customer_repairs_status_check check (status in ('received', 'in_progress', 'ready', 'handed_over', 'returned_unrepaired') and revision >= 0 and (estimated_amount is null or estimated_amount >= 0) and (parts_cost is null or parts_cost >= 0) and (technician_cost is null or technician_cost >= 0) and ((status = 'received' and started_by is null and started_at is null and ready_by is null and ready_at is null and closed_by is null and closed_at is null) or (status = 'in_progress' and started_by is not null and started_at is not null and ready_by is null and ready_at is null and closed_by is null and closed_at is null) or (status = 'ready' and started_by is not null and started_at is not null and ready_by is not null and ready_at is not null and closed_by is null and closed_at is null) or (status = 'handed_over' and started_by is not null and started_at is not null and ready_by is not null and ready_at is not null and closed_by is not null and closed_at is not null) or (status = 'returned_unrepaired' and closed_by is not null and closed_at is not null)))");
        }
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('alter table cash_movements drop constraint cash_movements_source_check');
            DB::statement('alter table cash_movements add constraint cash_movements_source_check check (amount > 0 and ((cashbox_transfer_id is null and ('.self::PRIOR_MOVEMENT_SOURCES.")) or (cashbox_transfer_id is not null and ((type = 'cash_deposit' and direction = 'in') or (type = 'cash_withdrawal' and direction = 'out')) and cash_intake_id is null and sale_payment_id is null and customer_payment_id is null and cash_payout_id is null and expense_id is null and supplier_cash_payout_id is null and supplier_payment_id is null)))");

            DB::statement('alter table cash_intakes drop constraint cash_intakes_state_check');
            DB::statement("alter table cash_intakes add constraint cash_intakes_state_check check (amount > 0 and ((source_type = 'sale' and checkout_attempt_id is not null and customer_id is null) or (source_type = 'customer_payment' and customer_id is not null and checkout_attempt_id is null)) and ((status = 'pending' and pending_source is not null) or (status = 'completed' and pending_source is null and completed_at is not null) or (status = 'released' and pending_source is null and released_by is not null and release_note is not null)))");

            DB::statement('alter table customer_repairs drop constraint customer_repairs_status_check');
            DB::statement("alter table customer_repairs add constraint customer_repairs_status_check check (status in ('received', 'in_progress', 'ready', 'handed_over', 'returned_unrepaired') and revision >= 0 and (estimated_amount is null or estimated_amount >= 0) and ((status = 'received' and started_by is null and started_at is null and ready_by is null and ready_at is null and closed_by is null and closed_at is null) or (status = 'in_progress' and started_by is not null and started_at is not null and ready_by is null and ready_at is null and closed_by is null and closed_at is null) or (status = 'ready' and started_by is not null and started_at is not null and ready_by is not null and ready_at is not null and closed_by is null and closed_at is null) or (status = 'handed_over' and started_by is not null and started_at is not null and ready_by is not null and ready_at is not null and closed_by is not null and closed_at is not null) or (status = 'returned_unrepaired' and closed_by is not null and closed_at is not null)))");
        }

        Schema::table('cash_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('customer_repair_payment_id');
        });

        Schema::table('cash_intakes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('customer_repair_id');
        });

        Schema::dropIfExists('customer_repair_card_approvals');
        Schema::dropIfExists('customer_repair_payments');

        Schema::table('customer_repairs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('terminal_payment_terminal_id');
            $table->dropConstrainedForeignId('terminal_payment_started_by');
            $table->dropColumn([
                'parts_cost',
                'technician_cost',
                'terminal_payment_key',
                'terminal_payment_request_key',
                'terminal_payment_cleared_key',
                'terminal_payment_amount',
                'terminal_payment_started_at',
            ]);
        });
    }
};
