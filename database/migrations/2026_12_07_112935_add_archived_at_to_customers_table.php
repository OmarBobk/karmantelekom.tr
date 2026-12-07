<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Archiving is reversible: an archived customer keeps the row, its sales, debts, payments,
     * and repairs, and is only left out of new sale and repair selection. The actor and time of
     * each archive and restore are in the customers activity log.
     */
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable()->after('created_by');
        });
    }

    /**
     * Reverse the migrations. Rolling back makes every archived customer selectable again.
     */
    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('archived_at');
        });
    }
};
