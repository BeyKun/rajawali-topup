<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ClearApplicationData extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:clear-data
        {--force : Jalankan tanpa konfirmasi interaktif}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Hapus semua data aplikasi (transaksi, voucher, produk, promo, outlet, log, user lain) kecuali 2 user Super Admin (Rajawali & AFE) serta master wilayah Indonesia.';

    /**
     * Tables cleared in foreign-key-safe order.
     * Master region tables (provinces, cities, districts, villages) are preserved.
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
        'categories',
        'promo_banners',
        'promo_vouchers',
        'telkomsel_areas',
        'outlet_profiles',
        'admin_cities',
        'personal_access_tokens',
        'password_reset_tokens',
        'sessions',
        'jobs',
        'job_batches',
        'failed_jobs',
    ];

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $preservedEmails = array_values(array_unique([
            (string) env('SEED_SUPER_ADMIN_EMAIL', 'admin@rajawalitopup.com'),
            (string) env('SEED_AFE_SUPER_ADMIN_EMAIL', 'admin@afedigi.com'),
        ]));

        if (! $this->option('force')) {
            $this->warn('PERINGATAN: Command ini akan menghapus SEMUA data transaksi, voucher, produk, promo, outlet, log, dan user lain!');
            $this->info('User yang dipertahankan: '.implode(', ', $preservedEmails));
            $this->info('Master wilayah Indonesia (provinces, cities, districts, villages) tetap dipertahankan.');

            if (! $this->confirm('Apakah Anda yakin ingin melanjutkan?', false)) {
                $this->info('Dibatalkan. Tidak ada data yang dihapus.');

                return self::SUCCESS;
            }
        }

        $summary = [];

        DB::transaction(function () use ($preservedEmails, &$summary): void {
            foreach (self::TABLES_TO_CLEAR as $table) {
                if (! Schema::hasTable($table)) {
                    continue;
                }

                $deleted = DB::table($table)->delete();
                $summary[] = [$table, $deleted];
            }

            $deletedUsers = User::query()
                ->where(function ($query) use ($preservedEmails): void {
                    $query->whereNull('email')
                        ->orWhereNotIn('email', $preservedEmails);
                })
                ->delete();

            $summary[] = ['users (selain 2 super admin)', $deletedUsers];
        });

        $this->table(['Tabel', 'Baris Dihapus'], $summary);

        $remainingUsers = User::query()
            ->orderBy('id')
            ->get(['id', 'name', 'email', 'role'])
            ->map(fn (User $user): array => [
                $user->id,
                $user->name,
                $user->email ?? '-',
                $user->role->value,
            ])
            ->all();

        $this->newLine();
        $this->info('Data berhasil dibersihkan. User yang tersisa:');
        $this->table(['ID', 'Nama', 'Email', 'Role'], $remainingUsers);

        return self::SUCCESS;
    }
}
