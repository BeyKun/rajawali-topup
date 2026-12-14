<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\City;
use App\Models\District;
use App\Models\OutletProfile;
use App\Models\Province;
use App\Models\User;
use App\Models\Village;
use App\Support\Phone;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class SikkaOutletUserSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed outlet users and profiles from database/data/sikka_outlets.csv.
     *
     * Idempotent: matching is keyed by normalized phone (`628xxx`). Passwords
     * are only assigned on newly created accounts so existing users' custom
     * passwords are never overwritten, and existing refund methods are preserved.
     */
    public function run(): void
    {
        $csvPath = database_path('data/sikka_outlets.csv');

        if (! file_exists($csvPath)) {
            $this->command?->warn("Outlet CSV file not found at {$csvPath}. Skipping.");

            return;
        }

        $handle = fopen($csvPath, 'r');

        if ($handle === false) {
            $this->command?->error("Unable to open {$csvPath}.");

            return;
        }

        // Skip header row
        fgetcsv($handle);

        $rows = [];
        $lineNumber = 1;

        while (($row = fgetcsv($handle)) !== false) {
            $lineNumber++;

            if (count($row) < 9 || trim((string) $row[0]) === '') {
                continue;
            }

            $rows[] = [
                'line' => $lineNumber,
                'outlet_id' => trim((string) $row[0]),
                'name' => trim((string) $row[1]),
                'phone' => Phone::normalizeTo62(trim((string) $row[2])),
                'outlet_name' => trim((string) $row[3]),
                'province' => trim((string) $row[4]),
                'city' => trim((string) $row[5]),
                'district' => trim((string) $row[6]),
                'village' => trim((string) $row[7]),
                'address' => trim((string) $row[8]),
            ];
        }

        fclose($handle);

        if ($rows === []) {
            $this->command?->warn('No outlet rows found in CSV.');

            return;
        }

        // Pre-load region lookup maps into memory
        $provinceMap = [];
        foreach (Province::query()->get(['id', 'name']) as $province) {
            $provinceMap[$this->normalizeRegionName($province->name)] = $province->id;
        }

        if ($provinceMap === []) {
            $this->command?->error('Master wilayah belum di-seed. Jalankan `php artisan db:seed --class=IndonesianRegionSeeder` terlebih dahulu.');

            return;
        }

        $cityMap = [];
        foreach (City::query()->get(['id', 'province_id', 'name']) as $city) {
            $cityMap[$city->province_id][$this->normalizeCityName($city->name)] = $city->id;
        }

        // Only load districts & villages for cities referenced by this CSV
        $targetCityIds = [];
        foreach ($rows as $row) {
            $provId = $provinceMap[$this->normalizeRegionName($row['province'])] ?? null;
            if ($provId !== null) {
                $cityId = $cityMap[$provId][$this->normalizeCityName($row['city'])] ?? null;
                if ($cityId !== null) {
                    $targetCityIds[$cityId] = $cityId;
                }
            }
        }

        $districtMap = [];
        $targetDistrictIds = [];
        if ($targetCityIds !== []) {
            foreach (District::query()->whereIn('city_id', array_values($targetCityIds))->get(['id', 'city_id', 'name']) as $district) {
                $districtMap[$district->city_id][$this->normalizeRegionName($district->name)] = $district->id;
                $targetDistrictIds[] = $district->id;
            }
        }

        $villageMap = [];
        if ($targetDistrictIds !== []) {
            foreach (Village::query()->whereIn('district_id', $targetDistrictIds)->get(['id', 'district_id', 'name']) as $village) {
                $villageMap[$village->district_id][$this->normalizeVillageName($village->name)] = $village->id;
            }
        }

        $defaultPassword = (string) config('outlet.default_password', 'rajawali123');
        $hashedPassword = Hash::make($defaultPassword);
        $now = now();

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $warnings = [];

        DB::transaction(function () use (
            $rows,
            $provinceMap,
            $cityMap,
            $districtMap,
            $villageMap,
            $hashedPassword,
            $now,
            &$created,
            &$updated,
            &$skipped,
            &$warnings
        ): void {
            foreach ($rows as $row) {
                $provId = $provinceMap[$this->normalizeRegionName($row['province'])] ?? null;
                $cityId = $provId !== null ? ($cityMap[$provId][$this->normalizeCityName($row['city'])] ?? null) : null;
                $districtId = $cityId !== null ? ($districtMap[$cityId][$this->normalizeRegionName($row['district'])] ?? null) : null;
                $villageId = $districtId !== null ? ($villageMap[$districtId][$this->normalizeVillageName($row['village'])] ?? null) : null;

                if ($provId === null || $cityId === null || $districtId === null || $villageId === null) {
                    $skipped++;
                    $warnings[] = "Baris {$row['line']} (ID {$row['outlet_id']}): wilayah tidak ditemukan ({$row['province']} / {$row['city']} / {$row['district']} / {$row['village']}).";

                    continue;
                }

                if ($row['phone'] === '') {
                    $skipped++;
                    $warnings[] = "Baris {$row['line']} (ID {$row['outlet_id']}): nomor HP kosong.";

                    continue;
                }

                $user = User::query()->firstOrNew(['phone' => $row['phone']]);
                $isNew = ! $user->exists;

                // Prevent outlet_id unique constraint collision with a different user
                $conflictingOutlet = OutletProfile::query()
                    ->where('outlet_id', $row['outlet_id'])
                    ->when($user->exists, fn ($q) => $q->where('user_id', '!=', $user->id))
                    ->exists();

                if ($conflictingOutlet) {
                    $skipped++;
                    $warnings[] = "Baris {$row['line']} (ID {$row['outlet_id']}, HP {$row['phone']}): ID Outlet sudah digunakan akun lain.";

                    continue;
                }

                $user->name = $row['name'] !== '' ? $row['name'] : $row['outlet_name'];
                $user->role = UserRole::Customer;
                $user->province_id = $provId;
                $user->city_id = $cityId;
                $user->email_verified_at = $user->email_verified_at ?? $now;

                if ($isNew) {
                    $user->password = $hashedPassword;
                }

                $user->save();

                OutletProfile::query()->updateOrCreate(
                    ['user_id' => $user->id],
                    [
                        'outlet_id' => $row['outlet_id'],
                        'outlet_name' => $row['outlet_name'] !== '' ? $row['outlet_name'] : $user->name,
                        'whatsapp' => $row['phone'],
                        'province_id' => $provId,
                        'city_id' => $cityId,
                        'district_id' => $districtId,
                        'village_id' => $villageId,
                        'address' => $row['address'] !== '' ? $row['address'] : '-',
                    ],
                );

                if ($isNew) {
                    $created++;
                } else {
                    $updated++;
                }
            }
        });

        $this->command?->info("SikkaOutletUserSeeder selesai: {$created} dibuat, {$updated} diperbarui, {$skipped} dilewati (total CSV: ".count($rows).').');

        foreach ($warnings as $warning) {
            $this->command?->warn($warning);
        }
    }

    private function normalizeRegionName(string $name): string
    {
        $clean = preg_replace('/\s+/', ' ', trim($name)) ?? trim($name);

        return strtoupper($clean);
    }

    private function normalizeCityName(string $name): string
    {
        $upper = $this->normalizeRegionName($name);
        $stripped = preg_replace('/^(KABUPATEN|KAB\.?|KOTA)\s+/i', '', $upper) ?? $upper;

        return trim($stripped);
    }

    private function normalizeVillageName(string $name): string
    {
        $upper = $this->normalizeRegionName($name);
        $stripped = preg_replace('/^(KELURAHAN|KEL\.?|DESA)\s+/i', '', $upper) ?? $upper;

        return trim($stripped);
    }
}
