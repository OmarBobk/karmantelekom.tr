<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Corrected customer contact details stored on one repair. Null means "use the linked
 * customer", so existing repairs keep their current display without a data change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_repairs', function (Blueprint $table): void {
            $table->string('contact_name', 120)->nullable()->after('customer_id');
            $table->string('contact_phone', 30)->nullable()->after('contact_name');
            $table->string('contact_phone_normalized', 16)->nullable()->after('contact_phone');
            $table->index(['store_id', 'contact_phone_normalized'], 'customer_repairs_store_contact_phone_index');
        });
    }

    public function down(): void
    {
        Schema::table('customer_repairs', function (Blueprint $table): void {
            $table->dropIndex('customer_repairs_store_contact_phone_index');
            $table->dropColumn(['contact_name', 'contact_phone', 'contact_phone_normalized']);
        });
    }
};
