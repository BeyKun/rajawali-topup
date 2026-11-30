<?php

use App\Enums\VoucherStatus;
use App\Models\City;
use App\Models\Order;
use App\Models\Product;
use App\Models\Province;
use App\Models\User;
use App\Models\Voucher;
use Database\Seeders\AdminUserSeeder;
use Database\Seeders\AfeSuperAdminSeeder;

test('app:clear-data deletes all operational data and other users while preserving super admin, afe admin, and region masters', function () {
    $this->seed(AdminUserSeeder::class);
    $this->seed(AfeSuperAdminSeeder::class);

    $province = Province::create(['code' => '31', 'name' => 'DKI Jakarta']);
    $city = City::create([
        'province_id' => $province->id,
        'province_code' => '31',
        'code' => '31.71',
        'name' => 'Jakarta Pusat',
    ]);

    $customer = User::factory()->customer()->create([
        'name' => 'Outlet Contoh',
        'email' => null,
        'phone' => '6281234567890',
    ]);
    completeOutletProfile($customer, $city);

    $kabAdmin = User::factory()->kabupatenAdmin()->create([
        'email' => 'kabadmin@example.com',
        'city_id' => $city->id,
    ]);

    $product = Product::factory()->create();
    $voucher = Voucher::factory()->create([
        'product_id' => $product->id,
        'status' => VoucherStatus::Available,
    ]);
    Order::factory()->create([
        'user_id' => $customer->id,
        'product_id' => $product->id,
        'voucher_id' => $voucher->id,
    ]);

    $this->artisan('app:clear-data', ['--force' => true])
        ->assertSuccessful();

    // Only the 2 super admins remain
    expect(User::query()->count())->toBe(2)
        ->and(User::query()->where('email', 'admin@rajawalitopup.com')->exists())->toBeTrue()
        ->and(User::query()->where('email', 'admin@afedigi.com')->exists())->toBeTrue()
        ->and(User::query()->whereKey($customer->id)->exists())->toBeFalse()
        ->and(User::query()->whereKey($kabAdmin->id)->exists())->toBeFalse();

    // Operational tables are cleared
    expect(Order::query()->count())->toBe(0)
        ->and(Voucher::query()->count())->toBe(0)
        ->and(Product::withTrashed()->count())->toBe(0);

    // Master region data is preserved
    expect(Province::query()->whereKey($province->id)->exists())->toBeTrue()
        ->and(City::query()->whereKey($city->id)->exists())->toBeTrue();
});

test('app:clear-data aborts when confirmation is declined', function () {
    $this->seed(AdminUserSeeder::class);
    $customer = User::factory()->customer()->create();

    $this->artisan('app:clear-data')
        ->expectsConfirmation('Apakah Anda yakin ingin melanjutkan?', 'no')
        ->assertSuccessful();

    expect(User::query()->whereKey($customer->id)->exists())->toBeTrue();
});
