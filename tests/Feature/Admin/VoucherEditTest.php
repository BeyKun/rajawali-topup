<?php

use App\Enums\UserRole;
use App\Enums\VoucherStatus;
use App\Models\City;
use App\Models\Product;
use App\Models\Province;
use App\Models\User;
use App\Models\Voucher;

beforeEach(function () {
    $this->withoutVite();
    $this->admin = User::factory()->admin()->create(['role' => UserRole::SuperAdmin]);
    $this->product = Product::factory()->create([
        'hpp_price' => 20000,
        'sell_price' => 20400,
    ]);
    $this->otherProduct = Product::factory()->create([
        'name' => 'Paket Khusus 15GB',
        'quota_description' => '15 GB Kuota Malam',
        'hpp_price' => 50000,
        'sell_price' => 51000,
    ]);
});

test('super admin can reassign a voucher to another catalog without affecting other vouchers', function () {
    $voucher1 = Voucher::factory()->create([
        'product_id' => $this->product->id,
        'serial_number' => '111122223333',
        'status' => VoucherStatus::Available,
    ]);
    $voucher2 = Voucher::factory()->create([
        'product_id' => $this->product->id,
        'serial_number' => '555566667777',
        'status' => VoucherStatus::Available,
    ]);

    $response = $this->actingAs($this->admin)
        ->put("/admin/vouchers/{$voucher1->serial_number}", [
            'product_id' => $this->otherProduct->id,
            'serial_number' => '111122223333',
            'status' => 'AVAILABLE',
        ]);

    $response->assertRedirect('/admin/vouchers');

    $voucher1->refresh();
    $voucher2->refresh();

    expect($voucher1->product_id)->toBe($this->otherProduct->id)
        ->and($voucher1->product->name)->toBe('Paket Khusus 15GB')
        ->and((float) $voucher1->product->sell_price)->toBe(51000.0);

    expect($voucher2->product_id)->toBe($this->product->id)
        ->and((float) $voucher2->product->sell_price)->toBe(20400.0);
});

test('updating voucher with new hrn encrypts and saves it', function () {
    $voucher = Voucher::factory()->create([
        'product_id' => $this->product->id,
        'serial_number' => '111122223333',
        'hrn' => '71125613431848001',
        'status' => VoucherStatus::Available,
    ]);

    $newHrn = '99998888777766665';

    $response = $this->actingAs($this->admin)
        ->put("/admin/vouchers/{$voucher->id}", [
            'product_id' => $this->product->id,
            'serial_number' => '111122223333',
            'hrn' => $newHrn,
            'status' => 'AVAILABLE',
        ]);

    $response->assertRedirect('/admin/vouchers');

    $voucher->refresh();
    expect($voucher->hrn)->toBe($newHrn);
});

test('super admin can update assigned cities of voucher', function () {
    $province = Province::query()->create(['name' => 'Jawa Barat']);
    $city1 = City::query()->create(['province_id' => $province->id, 'name' => 'Kota Bandung']);
    $city2 = City::query()->create(['province_id' => $province->id, 'name' => 'Kota Cirebon']);

    $voucher = Voucher::factory()->create([
        'product_id' => $this->product->id,
        'serial_number' => '111122223333',
        'hrn' => '71125613431848001',
        'status' => VoucherStatus::Available,
    ]);

    $response = $this->actingAs($this->admin)
        ->put("/admin/vouchers/{$voucher->id}", [
            'product_id' => $this->product->id,
            'serial_number' => '111122223333',
            'status' => 'AVAILABLE',
            'city_ids' => [$city1->id, $city2->id],
        ]);

    $response->assertRedirect('/admin/vouchers');

    $voucher->refresh();
    expect($voucher->cities->pluck('id')->all())->toEqualCanonicalizing([$city1->id, $city2->id]);
});

test('kabupaten admin cannot edit voucher belonging to another city', function () {
    $province = Province::query()->create(['name' => 'Jawa Barat']);
    $city1 = City::query()->create(['province_id' => $province->id, 'name' => 'Kota Bandung']);
    $city2 = City::query()->create(['province_id' => $province->id, 'name' => 'Kota Cirebon']);

    $kabAdmin = User::factory()->create([
        'role' => UserRole::KabupatenAdmin,
        'city_id' => $city1->id,
    ]);

    $otherCityVoucher = Voucher::factory()->create([
        'product_id' => $this->product->id,
        'serial_number' => '555566667777',
        'hrn' => '71125613431848001',
        'city_id' => $city2->id,
        'status' => VoucherStatus::Available,
    ]);

    $response = $this->actingAs($kabAdmin)
        ->put("/admin/vouchers/{$otherCityVoucher->id}", [
            'product_id' => $this->product->id,
            'serial_number' => '555566667777',
            'status' => 'AVAILABLE',
        ]);

    $response->assertForbidden();
});

test('edit voucher validates duplicate serial number', function () {
    Voucher::factory()->create([
        'product_id' => $this->product->id,
        'serial_number' => '111122223333',
    ]);
    $voucher2 = Voucher::factory()->create([
        'product_id' => $this->product->id,
        'serial_number' => '444455556666',
    ]);

    $response = $this->actingAs($this->admin)
        ->put("/admin/vouchers/{$voucher2->id}", [
            'product_id' => $this->product->id,
            'serial_number' => '111122223333',
            'status' => 'AVAILABLE',
        ]);

    $response->assertSessionHasErrors('serial_number');
});

test('admin cannot update voucher that has been redeemed', function () {
    $voucher = Voucher::factory()->create([
        'product_id' => $this->product->id,
        'serial_number' => '111122223333',
        'status' => VoucherStatus::Redeemed,
    ]);

    $response = $this->actingAs($this->admin)
        ->put("/admin/vouchers/{$voucher->id}", [
            'product_id' => $this->product->id,
            'serial_number' => '111122223333',
            'status' => 'AVAILABLE',
        ]);

    $response->assertSessionHasErrors('voucher');
    $voucher->refresh();
    expect($voucher->status)->toBe(VoucherStatus::Redeemed);
});

test('admin cannot delete voucher that has been redeemed', function () {
    $voucher = Voucher::factory()->create([
        'product_id' => $this->product->id,
        'serial_number' => '111122223333',
        'status' => VoucherStatus::Redeemed,
    ]);

    $response = $this->actingAs($this->admin)
        ->delete("/admin/vouchers/{$voucher->id}");

    $response->assertSessionHasErrors('voucher');
    expect(Voucher::query()->whereKey($voucher->id)->exists())->toBeTrue();
});
