<?php

use App\Enums\VoucherStatus;
use App\Models\City;
use App\Models\Product;
use App\Models\Province;
use App\Models\User;
use App\Models\Voucher;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->withoutVite();
    $this->admin = User::factory()->admin()->create();
});

/**
 * Create a product with a number of AVAILABLE and RESERVED vouchers.
 */
function catalogRow(int $available = 0, int $reserved = 0, array $attributes = []): Product
{
    $product = Product::factory()->create($attributes);

    if ($available > 0) {
        Voucher::factory()->count($available)->create([
            'product_id' => $product->id,
            'status' => VoucherStatus::Available,
        ]);
    }

    if ($reserved > 0) {
        Voucher::factory()->count($reserved)->create([
            'product_id' => $product->id,
            'status' => VoucherStatus::Reserved,
        ]);
    }

    return $product;
}

test('catalog index lists grouped packages with live stock counts', function () {
    catalogRow(available: 3, reserved: 2, attributes: ['name' => 'Internet 5 Hari', 'sort_order' => 1]);
    catalogRow(available: 0, reserved: 0, attributes: ['name' => 'Internet 7 Hari', 'sort_order' => 2]);

    $this->actingAs($this->admin)
        ->get('/admin/products')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/products/Index')
            ->has('products.data', 2)
            ->where('products.data.0.name', 'Internet 5 Hari')
            ->where('products.data.0.available_stock', 3)
            ->where('products.data.0.reserved_stock', 2)
            ->where('products.data.0.total_stock', 5)
            ->where('summary.total_products', 2)
            ->where('summary.available_stock', 3)
        );
});

test('catalog index can filter to low and empty stock', function () {
    catalogRow(available: 1, attributes: ['name' => 'Low Stock', 'sort_order' => 1]);
    catalogRow(available: 0, attributes: ['name' => 'Empty Stock', 'sort_order' => 2]);
    catalogRow(available: 9, attributes: ['name' => 'Healthy Stock', 'sort_order' => 3]);

    $this->actingAs($this->admin)
        ->get('/admin/products?stock=low')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('products.data', 2)
        );

    $this->actingAs($this->admin)
        ->get('/admin/products?stock=empty')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('products.data', 1)
            ->where('products.data.0.name', 'Empty Stock')
        );
});

test('catalog index searches by name and quota', function () {
    catalogRow(available: 1, attributes: ['name' => 'Internet 5 Hari', 'quota_description' => '4 GB']);
    catalogRow(available: 1, attributes: ['name' => 'Combo Sakti', 'quota_description' => '20 GB']);

    $this->actingAs($this->admin)
        ->get('/admin/products?search=Sakti')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('products.data', 1)
            ->where('products.data.0.name', 'Combo Sakti')
        );
});

test('a super admin can create and update a catalog package with automatic margin calculation', function () {
    $this->actingAs($this->admin)
        ->post('/admin/products', [
            'name' => 'Telkomsel 10GB 7 Hari',
            'quota_description' => '10 GB Kuota Utama 7 Hari',
            'validity_days' => 7,
            'region' => 'Nasional',
            'hpp_price' => 25000,
            'margin_percentage' => 2,
            'is_active' => true,
            'sort_order' => 1,
        ])
        ->assertRedirect();

    $product = Product::query()->where('name', 'Telkomsel 10GB 7 Hari')->sole();

    expect((float) $product->hpp_price)->toBe(25000.0)
        ->and((float) $product->sell_price)->toBe(25500.0)
        ->and($product->validity_days)->toBe(7)
        ->and($product->is_active)->toBeTrue();

    $this->actingAs($this->admin)
        ->put("/admin/products/{$product->id}", [
            'name' => 'Telkomsel 12GB 7 Hari',
            'quota_description' => '12 GB Kuota Utama 7 Hari',
            'validity_days' => 7,
            'region' => 'Nasional',
            'hpp_price' => 30000,
            'margin_percentage' => 5,
            'is_active' => false,
            'sort_order' => 5,
        ])
        ->assertRedirect();

    $product->refresh();

    expect($product->name)->toBe('Telkomsel 12GB 7 Hari')
        ->and((float) $product->hpp_price)->toBe(30000.0)
        ->and((float) $product->sell_price)->toBe(31500.0)
        ->and($product->is_active)->toBeFalse()
        ->and($product->sort_order)->toBe(5);
});

test('non-super-admin users cannot create or edit catalog packages', function () {
    $province = Province::create(['code' => '12', 'name' => 'Sumatera Utara']);
    $city = City::create(['province_id' => $province->id, 'province_code' => '12', 'code' => '12.01', 'name' => 'Medan']);
    $kabAdmin = User::factory()->kabupatenAdmin($province->id, $city->id)->create();
    $operator = User::factory()->operator()->create();
    $product = Product::factory()->create();

    $payload = [
        'name' => 'Paket Uji',
        'quota_description' => '5 GB',
        'validity_days' => 5,
        'hpp_price' => 20000,
        'margin_percentage' => 2,
        'is_active' => true,
        'sort_order' => 0,
    ];

    $this->actingAs($kabAdmin)->post('/admin/products', $payload)->assertForbidden();
    $this->actingAs($kabAdmin)->put("/admin/products/{$product->id}", $payload)->assertForbidden();
    $this->actingAs($operator)->post('/admin/products', $payload)->assertForbidden();
    $this->actingAs($operator)->put("/admin/products/{$product->id}", $payload)->assertForbidden();
});

test('super admin can create a catalog without validity_days using auto-parse or fallback 0', function () {
    $this->actingAs($this->admin)
        ->post('/admin/products', [
            'name' => 'Telkomsel 7GB 5 Hari',
            'quota_description' => '4 GB Nasional, 3 GB Lokal',
            'hpp_price' => 25000,
            'is_active' => true,
        ])
        ->assertRedirect();

    $parsedProduct = Product::query()->where('name', 'Telkomsel 7GB 5 Hari')->firstOrFail();
    expect($parsedProduct->validity_days)->toBe(5)
        ->and((float) $parsedProduct->sell_price)->toBe(25500.0);

    $this->actingAs($this->admin)
        ->post('/admin/products', [
            'name' => 'Paket Kuota Flex',
            'quota_description' => '10 GB Semua Jaringan',
            'hpp_price' => 30000,
            'is_active' => true,
        ])
        ->assertRedirect();

    $fallbackProduct = Product::query()->where('name', 'Paket Kuota Flex')->firstOrFail();
    expect($fallbackProduct->validity_days)->toBe(0)
        ->and((float) $fallbackProduct->sell_price)->toBe(30600.0);
});

test('updating a package validates its payload', function () {
    $product = Product::factory()->create();

    $this->actingAs($this->admin)
        ->put("/admin/products/{$product->id}", [
            'name' => '',
            'quota_description' => '',
            'validity_days' => -1,
            'hpp_price' => -1,
            'is_active' => true,
            'sort_order' => 0,
        ])
        ->assertSessionHasErrors(['name', 'quota_description', 'validity_days', 'hpp_price']);
});

test('a non-admin cannot access the catalog admin screen', function () {
    $customer = User::factory()->customer()->create();

    $this->actingAs($customer)
        ->get('/admin/products')
        ->assertForbidden();
});

test('kabupaten/wilayah admin sees catalog summary and row stock scoped strictly to their city', function () {
    $province = Province::create(['code' => '11', 'name' => 'Aceh']);
    $cityA = City::create(['province_id' => $province->id, 'province_code' => '11', 'code' => '11.01', 'name' => 'Aceh Selatan']);
    $cityB = City::create(['province_id' => $province->id, 'province_code' => '11', 'code' => '11.02', 'name' => 'Aceh Singkil']);
    $wilayahAdmin = User::factory()->kabupatenAdmin($province->id, $cityA->id)->create();

    // Product 1 in City A: 1 available voucher for City A, and 1 voucher belonging to City B
    $product1 = Product::factory()->create(['city_id' => $cityA->id, 'is_active' => true, 'sort_order' => 1]);
    Voucher::factory()->create(['product_id' => $product1->id, 'city_id' => $cityA->id, 'status' => VoucherStatus::Available]);
    Voucher::factory()->create(['product_id' => $product1->id, 'city_id' => $cityB->id, 'status' => VoucherStatus::Available]);

    // Product 2 in City A: 0 available voucher
    Product::factory()->create(['city_id' => $cityA->id, 'is_active' => false, 'sort_order' => 2]);

    // Product in City B: 10 vouchers for City B
    $productB = Product::factory()->create(['city_id' => $cityB->id, 'is_active' => true, 'sort_order' => 3]);
    Voucher::factory()->count(10)->create(['product_id' => $productB->id, 'city_id' => $cityB->id, 'status' => VoucherStatus::Available]);

    $this->actingAs($wilayahAdmin)
        ->get('/admin/products')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('products.data', 2)
            ->where('products.data.0.available_stock', 1)
            ->where('products.data.0.total_stock', 1)
            ->where('summary.total_products', 2)
            ->where('summary.active_products', 1)
            ->where('summary.available_stock', 1)
        );
});
