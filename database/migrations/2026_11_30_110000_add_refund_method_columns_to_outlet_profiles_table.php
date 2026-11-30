<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('outlet_profiles', function (Blueprint $table): void {
            $table->string('refund_type', 20)->nullable()->after('address');
            $table->string('refund_provider', 100)->nullable()->after('refund_type');
            $table->string('refund_account_number', 50)->nullable()->after('refund_provider');
            $table->string('refund_account_name', 150)->nullable()->after('refund_account_number');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('outlet_profiles', function (Blueprint $table): void {
            $table->dropColumn([
                'refund_type',
                'refund_provider',
                'refund_account_number',
                'refund_account_name',
            ]);
        });
    }
};
