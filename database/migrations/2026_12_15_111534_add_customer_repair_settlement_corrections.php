<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner-only correction of paid handed-over repair costs and received amounts. Payment rows stay
 * immutable; cash corrections append movements on the original session without rewriting its
 * closing snapshot.
 */
return new class extends Migration
{
    /**
     * Prior repair-payments movement rules, plus append-only repair fee cash corrections.
     */
    private const MOVEMENT_SOURCES = "(direction = 'in' and cash_intake_id is not null and cash_payout_id is null and expense_id is null and supplier_cash_payout_id is null and supplier_payment_id is null and customer_repair_settlement_correction_id is null and ((type = 'sale_cash' and sale_payment_id is not null and customer_payment_id is null and customer_repair_payment_id is null) or (type = 'customer_payment_cash' and customer_payment_id is not null and sale_payment_id is null and customer_repair_payment_id is null) or (type = 'repair_cash' and customer_repair_payment_id is not null and sale_payment_id is null and customer_payment_id is null))) or (direction = 'out' and type = 'expense_cash' and cash_payout_id is not null and expense_id is not null and cash_intake_id is null and sale_payment_id is null and customer_payment_id is null and customer_repair_payment_id is null and customer_repair_settlement_correction_id is null and supplier_cash_payout_id is null and supplier_payment_id is null) or (direction = 'out' and type = 'supplier_payment_cash' and supplier_cash_payout_id is not null and supplier_payment_id is not null and cash_intake_id is null and sale_payment_id is null and customer_payment_id is null and customer_repair_payment_id is null and customer_repair_settlement_correction_id is null and cash_payout_id is null and expense_id is null) or (type = 'repair_cash_correction_in' and direction = 'in' and customer_repair_settlement_correction_id is not null and cash_intake_id is null and sale_payment_id is null and customer_payment_id is null and customer_repair_payment_id is null and cash_payout_id is null and expense_id is null and supplier_cash_payout_id is null and supplier_payment_id is null) or (type = 'repair_cash_correction_out' and direction = 'out' and customer_repair_settlement_correction_id is not null and cash_intake_id is null and sale_payment_id is null and customer_payment_id is null and customer_repair_payment_id is null and cash_payout_id is null and expense_id is null and supplier_cash_payout_id is null and supplier_payment_id is null)";

    private const PRIOR_MOVEMENT_SOURCES = "(direction = 'in' and cash_intake_id is not null and cash_payout_id is null and expense_id is null and supplier_cash_payout_id is null and supplier_payment_id is null and ((type = 'sale_cash' and sale_payment_id is not null and customer_payment_id is null and customer_repair_payment_id is null) or (type = 'customer_payment_cash' and customer_payment_id is not null and sale_payment_id is null and customer_repair_payment_id is null) or (type = 'repair_cash' and customer_repair_payment_id is not null and sale_payment_id is null and customer_payment_id is null))) or (direction = 'out' and type = 'expense_cash' and cash_payout_id is not null and expense_id is not null and cash_intake_id is null and sale_payment_id is null and customer_payment_id is null and customer_repair_payment_id is null and supplier_cash_payout_id is null and supplier_payment_id is null) or (direction = 'out' and type = 'supplier_payment_cash' and supplier_cash_payout_id is not null and supplier_payment_id is not null and cash_intake_id is null and sale_payment_id is null and customer_payment_id is null and customer_repair_payment_id is null and cash_payout_id is null and expense_id is null)";

    public function up(): void
    {
        Schema::create('customer_repair_settlement_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('customer_repair_id');
            $table->unsignedBigInteger('customer_repair_payment_id');
            $table->decimal('previous_parts_cost', 15, 2)->nullable();
            $table->decimal('new_parts_cost', 15, 2)->nullable();
            $table->decimal('previous_technician_cost', 15, 2)->nullable();
            $table->decimal('new_technician_cost', 15, 2)->nullable();
            $table->decimal('previous_amount', 15, 2);
            $table->decimal('new_amount', 15, 2);
            $table->string('reason', 500);
            $table->foreignId('adjusted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('adjusted_at')->useCurrent();
            $table->string('request_key', 64)->unique();
            $table->char('request_fingerprint', 64);
            $table->timestamps();

            $table->foreign('customer_repair_id', 'cr_settle_corr_repair_fk')
                ->references('id')->on('customer_repairs')->restrictOnDelete();
            $table->foreign('customer_repair_payment_id', 'cr_settle_corr_payment_fk')
                ->references('id')->on('customer_repair_payments')->restrictOnDelete();
            $table->index(['customer_repair_payment_id', 'id'], 'cr_settle_corr_payment_id_index');
            $table->index(['customer_repair_id', 'id'], 'cr_settle_corr_repair_id_index');
        });

        Schema::table('cash_movements', function (Blueprint $table) {
            $table->unsignedBigInteger('customer_repair_settlement_correction_id')->nullable()->unique()->after('customer_repair_payment_id');
            $table->foreign('customer_repair_settlement_correction_id', 'cash_movements_cr_settle_corr_fk')
                ->references('id')->on('customer_repair_settlement_corrections')->restrictOnDelete();
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('alter table cash_movements drop constraint cash_movements_source_check');
            DB::statement('alter table cash_movements add constraint cash_movements_source_check check (amount > 0 and ((cashbox_transfer_id is null and ('.self::MOVEMENT_SOURCES.")) or (cashbox_transfer_id is not null and ((type = 'cash_deposit' and direction = 'in') or (type = 'cash_withdrawal' and direction = 'out')) and cash_intake_id is null and sale_payment_id is null and customer_payment_id is null and customer_repair_payment_id is null and customer_repair_settlement_correction_id is null and cash_payout_id is null and expense_id is null and supplier_cash_payout_id is null and supplier_payment_id is null)))");

            DB::statement('alter table customer_repair_settlement_corrections add constraint customer_repair_settlement_corrections_state_check check (previous_amount > 0 and new_amount > 0 and (previous_parts_cost is null or previous_parts_cost >= 0) and (new_parts_cost is null or new_parts_cost >= 0) and (previous_technician_cost is null or previous_technician_cost >= 0) and (new_technician_cost is null or new_technician_cost >= 0) and char_length(reason) > 0)');
        }
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('alter table cash_movements drop constraint cash_movements_source_check');
            DB::statement('alter table cash_movements add constraint cash_movements_source_check check (amount > 0 and ((cashbox_transfer_id is null and ('.self::PRIOR_MOVEMENT_SOURCES.")) or (cashbox_transfer_id is not null and ((type = 'cash_deposit' and direction = 'in') or (type = 'cash_withdrawal' and direction = 'out')) and cash_intake_id is null and sale_payment_id is null and customer_payment_id is null and customer_repair_payment_id is null and cash_payout_id is null and expense_id is null and supplier_cash_payout_id is null and supplier_payment_id is null)))");
        }

        Schema::table('cash_movements', function (Blueprint $table) {
            $table->dropForeign('cash_movements_cr_settle_corr_fk');
            $table->dropColumn('customer_repair_settlement_correction_id');
        });

        Schema::dropIfExists('customer_repair_settlement_corrections');
    }
};
