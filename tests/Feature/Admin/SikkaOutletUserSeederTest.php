<?php

use App\Enums\UserRole;
use App\Models\City;
use App\Models\District;
use App\Models\OutletProfile;
use App\Models\Province;
use App\Models\User;
use App\Models\Village;
use Database\Seeders\SikkaOutletUserSeeder;
use Illuminate\Support\Facades\Hash;

/**
 * Seed only Nusa Tenggara Timur -> Kabupaten Sikka regions from wilayah.csv
 * so the test runs fast while verifying against the exact production region data.
 */
function seedSikkaRegionsFromCsv(): void
{
    $csvPath = database_path('data/wilayah.csv');
    $handle = fopen($csvPath, 'r');
    expect($handle)->not->toBeFalse();

    fgetcsv($handle);

    $province = null;
    $city = null;
    $districtCodeToId = [];

    while (($row = fgetcsv($handle)) !== false) {
        $code = trim((string) ($row[0] ?? ''));
        $name = trim((string) ($row[1] ?? ''));

        if ($code === '53') {
            $province = Province::query()->create(['code' => $code, 'name' => $name]);
        } elseif ($code === '53.07' && $province !== null) {
            $city = City::query()->create([
                'province_id' => $province->id,
                'province_code' => '53',
                'code' => $code,
                'name' => $name,
            ]);
        } elseif (str_starts_with($code, '53.07.') && $city !== null) {
            $dots = substr_count($code, '.');

            if ($dots === 2) {
                $district = District::query()->create([
                    'city_id' => $city->id,
                    'city_code' => '53.07',
                    'code' => $code,
                    'name' => $name,
                ]);
                $districtCodeToId[$code] = $district->id;
            } elseif ($dots === 3) {
                $districtCode = substr($code, 0, strrpos($code, '.'));
                if (isset($districtCodeToId[$districtCode])) {
                    Village::query()->create([
                        'district_id' => $districtCodeToId[$districtCode],
                        'district_code' => $districtCode,
                        'code' => $code,
                        'name' => $name,
                    ]);
                }
            }
        }
    }

    fclose($handle);
}

test('SikkaOutletUserSeeder seeds all 523 outlets with default password rajawali123 and is idempotent', function () {
    seedSikkaRegionsFromCsv();

    $this->seed(SikkaOutletUserSeeder::class);

    // Every single row in sikka_outlets.csv must resolve and be inserted (523 outlets)
    expect(User::query()->where('role', UserRole::Customer)->count())->toBe(523)
        ->and(OutletProfile::query()->count())->toBe(523);

    // Spot-check first row (KEL. prefix stripped, phone normalized to 628xxx, default password)
    $first = User::query()->where('phone', '6281338593634')->with('outletProfile.district', 'outletProfile.village')->firstOrFail();
    expect($first->name)->toBe('agustus mboy')
        ->and($first->role)->toBe(UserRole::Customer)
        ->and(Hash::check('rajawali123', (string) $first->password))->toBeTrue()
        ->and($first->outletProfile?->outlet_id)->toBe('3301018491')
        ->and($first->outletProfile?->outlet_name)->toBe('ona12')
        ->and($first->outletProfile?->whatsapp)->toBe('6281338593634')
        ->and($first->outletProfile?->district?->name)->toBe('Alok Barat')
        ->and($first->outletProfile?->village?->name)->toBe('Hewuli');

    // Spot-check last row
    $last = User::query()->where('phone', '6282144962434')->with('outletProfile.district', 'outletProfile.village')->firstOrFail();
    expect($last->name)->toBe('CONSTANSYA ANIDLAH')
        ->and($last->outletProfile?->outlet_id)->toBe('3301003290')
        ->and($last->outletProfile?->district?->name)->toBe('Koting')
        ->and($last->outletProfile?->village?->name)->toBe('Koting D');

    // Change one user's password and set refund info, then re-run seeder to confirm idempotency
    $first->update(['password' => 'custom-secret-99']);
    $first->outletProfile->update([
        'refund_type' => 'ewallet',
        'refund_provider' => 'Dana',
        'refund_account_number' => '081338593634',
        'refund_account_name' => 'Agustus Mboy',
    ]);

    $this->seed(SikkaOutletUserSeeder::class);

    $first->refresh();
    $first->load('outletProfile');

    expect(User::query()->where('role', UserRole::Customer)->count())->toBe(523)
        ->and(OutletProfile::query()->count())->toBe(523)
        ->and(Hash::check('custom-secret-99', (string) $first->password))->toBeTrue()
        ->and($first->outletProfile->refund_provider)->toBe('Dana');
});
