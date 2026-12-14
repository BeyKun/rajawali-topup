<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CleanseCatalogAndTransactionData extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:cleanse-catalog-data
        {--force : Jalankan tanpa konfirmasi interaktif}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Hapus semua data voucher, transaksi (orders), dan katalog paket (products) beserta log terkait tanpa menghapus data user, outlet, promo, dan wilayah.';

    /**
     * Tables cleared in foreign-key-safe order.
     *
     * @var list<string>
     */
    private const TABLES_TO_CLEAR = [
        'telkomsel_api_logs',
        'voucher_ocr_logs',
        'orders',
        'voucher_cities',
        'vouchers',
        'products',
    ];

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if (! $this->option('force')) {
            $this->warn('PERINGATAN: Command ini akan menghapus SEMUA data voucher, transaksi (orders), katalog paket (products), dan log terkait!');
            $this->info('Data user (Super Admin, Admin Wilayah, Outlet), promo, dan master wilayah Indonesia tetap dipertahankan.');

            if (! $this->confirm('Apakah Anda yakin ingin melanjutkan?', false)) {
                $this->info('Dibatalkan. Tidak ada data yang dihapus.');

                return self::SUCCESS;
            }
        }

        $summary = [];

        DB::transaction(function () use (&$summary): void {
            foreach (self::TABLES_TO_CLEAR as $table) {
                if (! Schema::hasTable($table)) {
                    continue;
                }

                $deleted = DB::table($table)->delete();
                $summary[] = [$table, $deleted];
            }
        });

        $this->table(['Tabel', 'Baris Dihapus'], $summary);
        $this->info('Cleansing data voucher, transaksi, dan katalog paket selesai.');

        return self::SUCCESS;
    }
}
