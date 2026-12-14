<?php

use App\Enums\DiscountType;
use App\Enums\VoucherStatus;
use App\Models\City;
use App\Models\Order;
use App\Models\Product;
use App\Models\PromoVoucher;
use App\Models\Province;
use App\Models\User;
use App\Models\Voucher;

test('app:cleanse-catalog-data clears vouchers, orders, and products while preserving users, outlets, promos, and regions', function () {
    $admin = User::factory()->admin()->create();
    $province = Province::create(['code' => '31', 'name' => 'DKI Jakarta']);
    $city = City::create([
        'province_id' => $province->id,
        'province_code' => '31',
        'code' => '31.71',
        'name' => 'Jakarta Pusat',
    ]);

    $customer = User::factory()->customer()->create(['phone' => '6281234567890']);
    $profile = completeOutletProfile($customer, $city);

    $promo = PromoVoucher::query()->create([
        'code' => 'KEEP10',
        'title' => 'Promo Tetap Ada',
        'discount_type' => DiscountType::Fixed,
        'discount_value' => 10000,
        'min_spend' => 0,
        'start_date' => now()->toDateString(),
        'end_date' => now()->addMonth()->toDateString(),
        'is_active' => true,
    ]);

    $product = Product::factory()->create();
    $voucher = Voucher::factory()->create([
        'product_id' => $product->id,
        'status' => VoucherStatus::Available,
    ]);
    $voucher->cities()->attach($city->id);

    Order::factory()->create([
        'user_id' => $customer->id,
        'product_id' => $product->id,
        'voucher_id' => $voucher->id,
    ]);

    $this->artisan('app:cleanse-catalog-data', ['--force' => true])
        ->assertSuccessful();

    expect(Order::query()->count())->toBe(0)
        ->and(Voucher::query()->count())->toBe(0)
        ->and(Product::withTrashed()->count())->toBe(0);

    // Users, outlet profiles, promos, and regions are preserved
    expect(User::query()->whereKey($admin->id)->exists())->toBeTrue()
        ->and(User::query()->whereKey($customer->id)->exists())->toBeTrue()
        ->and($profile->fresh())->not->toBeNull()
        ->and(PromoVoucher::query()->whereKey($promo->id)->exists())->toBeTrue()
        ->and(Province::query()->whereKey($province->id)->exists())->toBeTrue()
        ->and(City::query()->whereKey($city->id)->exists())->toBeTrue();
});

test('app:cleanse-catalog-data aborts when confirmation is declined', function () {
    $product = Product::factory()->create();
    $voucher = Voucher::factory()->create(['product_id' => $product->id]);

    $this->artisan('app:cleanse-catalog-data')
        ->expectsConfirmation('Apakah Anda yakin ingin melanjutkan?', 'no')
        ->assertSuccessful();

    expect(Product::query()->whereKey($product->id)->exists())->toBeTrue()
        ->and(Voucher::query()->whereKey($voucher->id)->exists())->toBeTrue();
});
