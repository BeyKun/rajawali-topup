<?php

namespace App\Console\Commands;

use App\Enums\VoucherStatus;
use App\Events\CatalogUpdated;
use App\Models\Voucher;
use App\Services\TelkomselVoucherService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Hourly voucher cleansing job: checks every AVAILABLE voucher against the
 * Telkomsel /check API and deactivates (status = INACTIVE) any voucher whose
 * statusMessage is not "Tersedia", recording the exact reason returned.
 */
class CleanseProblematicVouchers extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'vouchers:cleanse {--limit=0 : Batas maksimal voucher yang dicek per eksekusi (0 = semua)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Cek voucher AVAILABLE ke API Telkomsel dan non-aktifkan voucher yang statusMessage-nya bukan Tersedia';

    /**
     * Execute the console command.
     */
    public function handle(TelkomselVoucherService $telkomsel): int
    {
        $limit = max(0, (int) $this->option('limit'));
        $delayMs = app()->runningUnitTests()
            ? 0
            : max(0, (int) config('telkomsel.cleanse_delay_ms', 1000));

        $query = Voucher::query()
            ->where('status', VoucherStatus::Available)
            ->orderBy('id');

        if ($limit > 0) {
            $query->limit($limit);
        }

        $voucherIds = $query->pluck('id');
        $total = $voucherIds->count();
        $checked = 0;
        $deactivated = 0;
        $skippedTransient = 0;

        $this->info("Memulai cleansing untuk {$total} voucher AVAILABLE...");

        foreach ($voucherIds as $index => $voucherId) {
            /** @var Voucher|null $voucher */
            $voucher = Voucher::query()->find($voucherId);

            if ($voucher === null || $voucher->status !== VoucherStatus::Available) {
                continue;
            }

            if ($index > 0 && $delayMs > 0) {
                usleep($delayMs * 1000);
            }

            try {
                $check = $telkomsel->checkVoucher($voucher->serial_number);
            } catch (Throwable $exception) {
                $skippedTransient++;
                Log::warning('Voucher cleansing skipped due to unexpected exception.', [
                    'voucher_id' => $voucher->id,
                    'serial_number' => $voucher->serial_number,
                    'error' => $exception->getMessage(),
                ]);

                continue;
            }

            $checked++;

            $statusMessage = trim((string) ($check['status_message'] ?? ''));

            if ($this->isTransientFailure($check, $statusMessage)) {
                $skippedTransient++;
                Log::warning('Voucher cleansing skipped due to transient API/network/rate-limit error.', [
                    'voucher_id' => $voucher->id,
                    'serial_number' => $voucher->serial_number,
                    'status_code' => $check['status_code'] ?? null,
                    'status_message' => $statusMessage,
                ]);

                continue;
            }

            if (strcasecmp($statusMessage, 'Tersedia') === 0) {
                continue;
            }

            $reason = $statusMessage !== '' ? $statusMessage : 'Status voucher bukan Tersedia';

            $wasDeactivated = DB::transaction(function () use ($voucherId, $reason, $check): bool {
                /** @var Voucher|null $locked */
                $locked = Voucher::query()
                    ->whereKey($voucherId)
                    ->where('status', VoucherStatus::Available)
                    ->lockForUpdate()
                    ->first();

                if ($locked === null) {
                    return false;
                }

                $locked->update([
                    'status' => VoucherStatus::Inactive,
                    'deactivation_reason' => $reason,
                    'deactivated_at' => now(),
                    'telkomsel_check_response' => $check['raw'] ?? $locked->telkomsel_check_response,
                ]);

                return true;
            });

            if ($wasDeactivated) {
                $deactivated++;
                Log::info('Voucher dinonaktifkan oleh cleansing cronjob.', [
                    'voucher_id' => $voucher->id,
                    'serial_number' => $voucher->serial_number,
                    'reason' => $reason,
                ]);
            }
        }

        if ($deactivated > 0) {
            CatalogUpdated::dispatchSafely('vouchers_cleansed');
        }

        $this->info("Cleansing selesai: dicek={$checked}, dinonaktifkan={$deactivated}, dilewati(error sementara)={$skippedTransient}.");

        return self::SUCCESS;
    }

    /**
     * Determine whether a Telkomsel /check response represents a transient
     * infrastructure/rate-limit failure rather than an actual voucher status.
     *
     * @param  array<string, mixed>  $check
     */
    private function isTransientFailure(array $check, string $statusMessage): bool
    {
        if ((int) ($check['status_code'] ?? 0) === TelkomselVoucherService::CHECK_STATUS_RATE_LIMIT) {
            return true;
        }

        $lower = strtolower($statusMessage);

        return str_starts_with($lower, 'connection error')
            || str_starts_with($lower, 'gateway error')
            || str_starts_with($lower, 'gateway unavailable')
            || $lower === 'gagal cek coba lagi';
    }
}
