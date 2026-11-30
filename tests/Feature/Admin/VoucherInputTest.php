<?php

use App\Enums\VoucherStatus;
use App\Models\City;
use App\Models\Product;
use App\Models\Province;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->withoutVite();
    config([
        'telkomsel.mock' => true,
        'telkomsel.gateway_url' => '',
    ]);
    $this->admin = User::factory()->admin()->create();
    $this->province = Province::create(['code' => '99', 'name' => 'Provinsi Default']);
    $this->city = City::create(['province_id' => $this->province->id, 'province_code' => '99', 'code' => '99.01', 'name' => 'Kota Default']);
    $this->product = Product::factory()->create([
        'name' => 'Telkomsel 7GB 5 Hari',
        'quota_description' => '7 GB Kuota Internet 5 Hari',
        'validity_days' => 5,
        'hpp_price' => 25000,
        'sell_price' => 25500,
        'is_active' => true,
    ]);
});

test('voucher create page renders with available active products dropdown', function () {
    Product::factory()->create(['is_active' => false]);

    $this->actingAs($this->admin)
        ->get('/admin/vouchers/create')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/vouchers/Create')
            ->has('products', 1)
            ->where('products.0.id', $this->product->id)
        );
});

test('check endpoint returns a preview without persisting anything', function () {
    $response = $this->actingAs($this->admin)
        ->postJson('/admin/vouchers/check', [
            'serial_number' => '300338120354',
        ]);

    $response->assertOk()
        ->assertJson([
            'is_valid' => true,
            'status_code' => 1,
        ]);

    expect(Voucher::query()->count())->toBe(0);
});

test('a valid voucher is stored as available with an encrypted hrn linked to the selected catalog product', function () {
    $serial = '300338120354';
    $hrn = '71125613431848001';

    $this->actingAs($this->admin)
        ->post('/admin/vouchers', [
            'product_id' => $this->product->id,
            'serial_number' => $serial,
            'hrn' => $hrn,
            'city_ids' => [$this->city->id],
        ])
        ->assertRedirect('/admin/vouchers');

    $voucher = Voucher::query()->where('serial_number', $serial)->sole();

    expect($voucher->status)->toBe(VoucherStatus::Available)
        ->and($voucher->product_id)->toBe($this->product->id)
        ->and($voucher->hrn)->toBe($hrn)
        ->and($voucher->created_by)->toBe($this->admin->id);

    expect(Product::query()->count())->toBe(1);

    $rawHrn = DB::table('vouchers')->where('id', $voucher->id)->value('hrn');

    expect($rawHrn)->not->toBe($hrn);
});

test('a valid 15-digit voucher input is truncated to 12 digits', function () {
    $serial = '500730332927';
    $hrn = '92225414690447797';

    $this->actingAs($this->admin)
        ->post('/admin/vouchers', [
            'product_id' => $this->product->id,
            'serial_number' => '5007 3033 2927 269',
            'hrn' => '92225 41469 04477 97',
            'city_ids' => [$this->city->id],
        ])
        ->assertRedirect('/admin/vouchers');

    $voucher = Voucher::query()->where('serial_number', $serial)->sole();

    expect($voucher->serial_number)->toBe('500730332927')
        ->and(strlen($voucher->serial_number))->toBe(12)
        ->and($voucher->status)->toBe(VoucherStatus::Available)
        ->and($voucher->hrn)->toBe($hrn);
});

test('two vouchers assigned to the same catalog share that single product', function () {
    $pairs = [
        ['300338120354', '71125613431848001'],
        ['300338120355', '71125613431848002'],
    ];

    foreach ($pairs as [$serial, $hrn]) {
        $this->actingAs($this->admin)
            ->post('/admin/vouchers', [
                'product_id' => $this->product->id,
                'serial_number' => $serial,
                'hrn' => $hrn,
                'city_ids' => [$this->city->id],
            ])
            ->assertRedirect('/admin/vouchers');
    }

    expect(Product::query()->count())->toBe(1)
        ->and(Voucher::query()->count())->toBe(2);
});

test('the catalog product_id is required and must be active', function () {
    $inactiveProduct = Product::factory()->create(['is_active' => false]);

    $this->actingAs($this->admin)
        ->post('/admin/vouchers', [
            'serial_number' => '300338120354',
            'hrn' => '71125613431848001',
            'city_ids' => [$this->city->id],
        ])
        ->assertSessionHasErrors('product_id');

    $this->actingAs($this->admin)
        ->post('/admin/vouchers', [
            'product_id' => $inactiveProduct->id,
            'serial_number' => '300338120354',
            'hrn' => '71125613431848001',
            'city_ids' => [$this->city->id],
        ])
        ->assertSessionHasErrors('product_id');

    expect(Voucher::query()->count())->toBe(0);
});

test('super admin voucher input requires city_ids', function () {
    $this->actingAs($this->admin)
        ->post('/admin/vouchers', [
            'product_id' => $this->product->id,
            'serial_number' => '300338120354',
            'hrn' => '71125613431848001',
        ])
        ->assertSessionHasErrors('city_ids');

    expect(Voucher::query()->count())->toBe(0);
});

test('an invalid or used voucher is rejected', function () {
    config(['telkomsel.mock' => false]);

    Http::fake([
        '*/check' => Http::response([
            'statusCode' => 3,
            'statusMessage' => 'Sudah Digunakan',
            'serialNumber' => '300338120999',
        ]),
    ]);

    $this->actingAs($this->admin)
        ->post('/admin/vouchers', [
            'product_id' => $this->product->id,
            'serial_number' => '300338120999',
            'hrn' => '71125613431848099',
            'city_ids' => [$this->city->id],
        ])
        ->assertSessionHasErrors('serial_number');

    expect(Voucher::query()->count())->toBe(0);
});

test('a duplicate serial number is rejected', function () {
    Voucher::factory()->create([
        'product_id' => $this->product->id,
        'serial_number' => '300338120354',
    ]);

    $this->actingAs($this->admin)
        ->post('/admin/vouchers', [
            'product_id' => $this->product->id,
            'serial_number' => '300338120354',
            'hrn' => '71125613431848001',
            'city_ids' => [$this->city->id],
        ])
        ->assertSessionHasErrors('serial_number');

    expect(Voucher::query()->where('serial_number', '300338120354')->count())->toBe(1);
});

test('voucher input validates serial and hrn length', function () {
    $this->actingAs($this->admin)
        ->post('/admin/vouchers', [
            'product_id' => $this->product->id,
            'serial_number' => '123',
            'hrn' => '456',
            'city_ids' => [$this->city->id],
        ])
        ->assertSessionHasErrors(['serial_number', 'hrn']);
});

test('an available or inactive voucher can be deleted but a redeemed one cannot', function () {
    $available = Voucher::factory()->create([
        'product_id' => $this->product->id,
        'status' => VoucherStatus::Available,
    ]);

    $inactive = Voucher::factory()->create([
        'product_id' => $this->product->id,
        'status' => VoucherStatus::Inactive,
        'deactivation_reason' => 'Sudah Digunakan',
    ]);

    $redeemed = Voucher::factory()->create([
        'product_id' => $this->product->id,
        'status' => VoucherStatus::Redeemed,
    ]);

    $this->actingAs($this->admin)
        ->delete("/admin/vouchers/{$available->id}")
        ->assertRedirect('/admin/vouchers');

    $this->assertDatabaseMissing('vouchers', ['id' => $available->id]);

    $this->actingAs($this->admin)
        ->delete("/admin/vouchers/{$inactive->id}")
        ->assertRedirect('/admin/vouchers');

    $this->assertDatabaseMissing('vouchers', ['id' => $inactive->id]);

    $this->actingAs($this->admin)
        ->delete("/admin/vouchers/{$redeemed->id}")
        ->assertSessionHasErrors('voucher');

    $this->assertDatabaseHas('vouchers', ['id' => $redeemed->id]);
});

test('super admin sees is_super_admin, products, and cities props on create page', function () {
    $province = Province::create(['code' => '32', 'name' => 'Jawa Barat']);
    City::create(['province_id' => $province->id, 'province_code' => '32', 'code' => '32.01', 'name' => 'Bogor']);

    $this->actingAs($this->admin)
        ->get('/admin/vouchers/create')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/vouchers/Create')
            ->where('is_super_admin', true)
            ->has('cities', 2)
            ->has('products', 1)
        );
});

test('super admin can assign multiple cities to a voucher', function () {
    $province = Province::create(['code' => '11', 'name' => 'Aceh']);
    $cityA = City::create(['province_id' => $province->id, 'province_code' => '11', 'code' => '11.01', 'name' => 'Aceh Selatan']);
    $cityB = City::create(['province_id' => $province->id, 'province_code' => '11', 'code' => '11.02', 'name' => 'Aceh Singkil']);
    $cityC = City::create(['province_id' => $province->id, 'province_code' => '11', 'code' => '11.03', 'name' => 'Aceh Barat']);

    $serial = '300338120354';
    $hrn = '71125613431848001';

    $this->actingAs($this->admin)
        ->post('/admin/vouchers', [
            'product_id' => $this->product->id,
            'serial_number' => $serial,
            'hrn' => $hrn,
            'city_ids' => [$cityA->id, $cityB->id],
        ])
        ->assertRedirect('/admin/vouchers');

    $voucher = Voucher::query()->where('serial_number', $serial)->sole();

    expect($voucher->cities()->count())->toBe(2)
        ->and($voucher->cities->pluck('id')->all())->toEqualCanonicalizing([$cityA->id, $cityB->id]);

    expect(Voucher::query()->forCity($cityA->id)->count())->toBe(1)
        ->and(Voucher::query()->forCity($cityB->id)->count())->toBe(1)
        ->and(Voucher::query()->forCity($cityC->id)->count())->toBe(0);
});

test('check endpoint returns invalid if voucher serial already exists in database', function () {
    Voucher::factory()->create([
        'product_id' => $this->product->id,
        'serial_number' => '300338120354',
    ]);

    $response = $this->actingAs($this->admin)
        ->postJson('/admin/vouchers/check', [
            'serial_number' => '300338120354',
        ]);

    $response->assertOk()
        ->assertJson([
            'is_valid' => false,
            'status_message' => 'Voucher dengan serial number 300338120354 sudah pernah ada di inventori.',
        ]);
});

test('store voucher fails validation when serial_number already exists in database', function () {
    Voucher::factory()->create([
        'product_id' => $this->product->id,
        'serial_number' => '300338120354',
    ]);

    $this->actingAs($this->admin)
        ->post('/admin/vouchers', [
            'product_id' => $this->product->id,
            'serial_number' => '300338120354',
            'hrn' => '71125613431848001',
            'city_ids' => [$this->city->id],
        ])
        ->assertSessionHasErrors([
            'serial_number' => 'Voucher dengan nomor seri ini sudah pernah ditambahkan ke inventori.',
        ]);
});
