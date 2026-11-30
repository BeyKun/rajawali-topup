<?php

use App\Enums\VoucherStatus;
use App\Models\Product;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->withoutVite();
    config([
        'telkomsel.mock' => false,
        'telkomsel.gateway_url' => '',
    ]);
});

test('vouchers:cleanse keeps available vouchers when statusMessage is Tersedia and deactivates problematic ones with reason', function () {
    $product = Product::factory()->create(['is_active' => true]);

    $goodVoucher = Voucher::factory()->create([
        'product_id' => $product->id,
        'serial_number' => '300338120001',
        'status' => VoucherStatus::Available,
    ]);

    $usedVoucher = Voucher::factory()->create([
        'product_id' => $product->id,
        'serial_number' => '300338120002',
        'status' => VoucherStatus::Available,
    ]);

    $invalidVoucher = Voucher::factory()->create([
        'product_id' => $product->id,
        'serial_number' => '300338120003',
        'status' => VoucherStatus::Available,
    ]);

    $redeemedVoucher = Voucher::factory()->create([
        'product_id' => $product->id,
        'serial_number' => '300338120004',
        'status' => VoucherStatus::Redeemed,
    ]);

    Http::fake([
        '*/check' => function ($request) {
            $sn = $request['serialNumber'] ?? '';

            return match ($sn) {
                '300338120001' => Http::response([
                    'statusCode' => 1,
                    'statusMessage' => 'Tersedia',
                    'serialNumber' => $sn,
                ], 200),
                '300338120002' => Http::response([
                    'statusCode' => 3,
                    'statusMessage' => 'Sudah Digunakan',
                    'serialNumber' => $sn,
                ], 200),
                '300338120003' => Http::response([
                    'statusCode' => -1,
                    'statusMessage' => 'Voucher Tidak Ditemukan',
                    'serialNumber' => $sn,
                ], 200),
                default => Http::response(['statusCode' => 1, 'statusMessage' => 'Tersedia'], 200),
            };
        },
    ]);

    $this->artisan('vouchers:cleanse')->assertSuccessful();

    $goodVoucher->refresh();
    $usedVoucher->refresh();
    $invalidVoucher->refresh();
    $redeemedVoucher->refresh();

    expect($goodVoucher->status)->toBe(VoucherStatus::Available)
        ->and($goodVoucher->deactivation_reason)->toBeNull();

    expect($usedVoucher->status)->toBe(VoucherStatus::Inactive)
        ->and($usedVoucher->deactivation_reason)->toBe('Sudah Digunakan')
        ->and($usedVoucher->deactivated_at)->not->toBeNull();

    expect($invalidVoucher->status)->toBe(VoucherStatus::Inactive)
        ->and($invalidVoucher->deactivation_reason)->toBe('Voucher Tidak Ditemukan')
        ->and($invalidVoucher->deactivated_at)->not->toBeNull();

    // Non-available vouchers are untouched
    expect($redeemedVoucher->status)->toBe(VoucherStatus::Redeemed);

    // Verify deactivation reason is exposed on /admin/vouchers index page
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)
        ->get('/admin/vouchers?status=INACTIVE')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('vouchers.data', 2)
            ->where('statusCounts.INACTIVE', 2)
        );
});

test('vouchers:cleanse skips transient rate limit errors without deactivating valid vouchers', function () {
    $product = Product::factory()->create(['is_active' => true]);

    $voucher = Voucher::factory()->create([
        'product_id' => $product->id,
        'serial_number' => '300338120099',
        'status' => VoucherStatus::Available,
    ]);

    Http::fake([
        '*/check' => Http::response(['message' => 'Too many requests'], 429),
    ]);

    $this->artisan('vouchers:cleanse')->assertSuccessful();

    $voucher->refresh();

    expect($voucher->status)->toBe(VoucherStatus::Available)
        ->and($voucher->deactivation_reason)->toBeNull();
});
