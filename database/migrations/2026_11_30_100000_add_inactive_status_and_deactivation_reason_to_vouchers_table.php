<?php

use App\Enums\VoucherStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            $table->string('deactivation_reason', 500)->nullable()->after('telkomsel_trace_id');
            $table->timestamp('deactivated_at')->nullable()->after('deactivation_reason');
        });

        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE vouchers DROP CONSTRAINT IF EXISTS vouchers_status_check');
            DB::statement("ALTER TABLE vouchers ADD CONSTRAINT vouchers_status_check CHECK (status IN ('AVAILABLE', 'RESERVED', 'REDEEMED', 'EXPIRED', 'FAILED', 'INACTIVE'))");
        } elseif ($driver === 'mysql' || $driver === 'mariadb') {
            DB::statement("ALTER TABLE vouchers MODIFY COLUMN status ENUM('AVAILABLE', 'RESERVED', 'REDEEMED', 'EXPIRED', 'FAILED', 'INACTIVE') NOT NULL DEFAULT 'AVAILABLE'");
        } elseif ($driver === 'sqlite') {
            Schema::table('vouchers', function (Blueprint $table) {
                $table->string('status', 50)->default(VoucherStatus::Available->value)->change();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE vouchers DROP CONSTRAINT IF EXISTS vouchers_status_check');
            DB::statement("ALTER TABLE vouchers ADD CONSTRAINT vouchers_status_check CHECK (status IN ('AVAILABLE', 'RESERVED', 'REDEEMED', 'EXPIRED', 'FAILED'))");
        } elseif ($driver === 'mysql' || $driver === 'mariadb') {
            DB::statement("ALTER TABLE vouchers MODIFY COLUMN status ENUM('AVAILABLE', 'RESERVED', 'REDEEMED', 'EXPIRED', 'FAILED') NOT NULL DEFAULT 'AVAILABLE'");
        }

        Schema::table('vouchers', function (Blueprint $table) {
            $table->dropColumn(['deactivation_reason', 'deactivated_at']);
        });
    }
};
