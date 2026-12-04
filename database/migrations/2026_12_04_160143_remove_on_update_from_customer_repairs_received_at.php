<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MariaDB/MySQL with explicit_defaults_for_timestamp=OFF turns the first non-null
 * TIMESTAMP column into DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP. The
 * original customer_repairs migration used $table->timestamp('received_at') without
 * useCurrent(), so later status or estimate updates rewrote the intake time.
 *
 * This forward change keeps existing values and the required NOT NULL timestamp,
 * but removes the automatic ON UPDATE rewrite. It does not repair rows already drifted.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('customer_repairs')) {
            return;
        }

        // Explicit DEFAULT CURRENT_TIMESTAMP without ON UPDATE matches the project's
        // useCurrent() create pattern and stops intake-time drift on later updates.
        DB::statement('ALTER TABLE `customer_repairs` MODIFY `received_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');
    }

    /**
     * Refuses to restore ON UPDATE CURRENT_TIMESTAMP, which silently corrupts intake times.
     */
    public function down(): void
    {
        throw new RuntimeException(
            'Refusing to roll back: restoring ON UPDATE CURRENT_TIMESTAMP on customer_repairs.received_at would rewrite intake times on later updates. Keep the forward fix or restore from backup.'
        );
    }
};
