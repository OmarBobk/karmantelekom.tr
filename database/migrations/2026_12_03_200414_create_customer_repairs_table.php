<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Customer-owned phones left at a branch for repair. Custody and an optional TRY estimate only;
     * payment collection and spare-parts stock are separate batches. No inventory movements.
     */
    public function up(): void
    {
        Schema::create('customer_repair_number_sequences', function (Blueprint $table) {
            $table->foreignId('store_id')->primary()->constrained()->restrictOnDelete();
            $table->unsignedInteger('last_number')->default(0);
            $table->timestamps();
        });

        Schema::create('customer_repairs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('reference', 32);
            $table->string('phone_model', 120);
            $table->string('imei', 32)->nullable();
            $table->string('reported_fault', 1000);
            $table->string('physical_condition', 500);
            $table->string('accessories_received', 500)->nullable();
            $table->string('status', 32);
            $table->decimal('estimated_amount', 15, 2)->nullable();
            $table->unsignedInteger('revision')->default(0);
            $table->string('request_key', 64)->unique();
            $table->char('request_fingerprint', 64);
            $table->foreignId('received_by')->constrained('users')->restrictOnDelete();
            // useCurrent() avoids MariaDB ON UPDATE CURRENT_TIMESTAMP on the first NOT NULL timestamp
            // when explicit_defaults_for_timestamp=OFF (see forward migration for installed copies).
            $table->timestamp('received_at')->useCurrent();
            $table->foreignId('started_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->foreignId('ready_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('ready_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['store_id', 'reference']);
            $table->unique(['store_id', 'sequence']);
            $table->index(['store_id', 'status', 'received_at']);
            $table->index(['store_id', 'imei']);
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("alter table customer_repairs add constraint customer_repairs_status_check check (status in ('received', 'in_progress', 'ready', 'handed_over', 'returned_unrepaired') and revision >= 0 and (estimated_amount is null or estimated_amount >= 0) and ((status = 'received' and started_by is null and started_at is null and ready_by is null and ready_at is null and closed_by is null and closed_at is null) or (status = 'in_progress' and started_by is not null and started_at is not null and ready_by is null and ready_at is null and closed_by is null and closed_at is null) or (status = 'ready' and started_by is not null and started_at is not null and ready_by is not null and ready_at is not null and closed_by is null and closed_at is null) or (status = 'handed_over' and started_by is not null and started_at is not null and ready_by is not null and ready_at is not null and closed_by is not null and closed_at is not null) or (status = 'returned_unrepaired' and closed_by is not null and closed_at is not null)))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_repairs');
        Schema::dropIfExists('customer_repair_number_sequences');
    }
};
