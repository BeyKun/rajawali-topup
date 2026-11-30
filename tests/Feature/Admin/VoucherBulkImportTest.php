<?php

use App\Models\City;
use App\Models\Product;
use App\Models\Province;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Http\UploadedFile;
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
        'name' => 'Telkomsel Flash Max',
        'quota_description' => '10 GB Kuota Utama 30 Hari',
        'hpp_price' => 25000,
        'sell_price' => 25500,
        'is_active' => true,
    ]);
});

test('bulk import stores all valid rows under the selected catalog product', function () {
    $content = implode("\n", [
        'serial_number,hrn',
        '300338120354,71125613431848001',
        '300338120355,71125613431848002',
    ]);

    $file = UploadedFile::fake()->createWithContent('vouchers.csv', $content);

    $this->actingAs($this->admin)
        ->post('/admin/vouchers/bulk', [
            'product_id' => $this->product->id,
            'file' => $file,
            'city_ids' => [$this->city->id],
        ])
        ->assertRedirect('/admin/vouchers/bulk');

    expect(Voucher::query()->count())->toBe(2)
        ->and(Product::query()->count())->toBe(1)
        ->and(Voucher::query()->where('product_id', $this->product->id)->count())->toBe(2);
});

test('bulk import requires an active product_id', function () {
    $content = implode("\n", [
        'serial_number,hrn',
        '300338120354,71125613431848001',
    ]);

    $file = UploadedFile::fake()->createWithContent('vouchers.csv', $content);

    $this->actingAs($this->admin)
        ->post('/admin/vouchers/bulk', [
            'file' => $file,
            'city_ids' => [$this->city->id],
        ])
        ->assertSessionHasErrors('product_id');

    expect(Voucher::query()->count())->toBe(0);
});

test('bulk import rejects batch if serials already exist in inventory', function () {
    Voucher::factory()->create([
        'product_id' => $this->product->id,
        'serial_number' => '300338120354',
    ]);

    $content = implode("\n", [
        'serial_number,hrn',
        '300338120354,71125613431848001',
        '300338120356,71125613431848003',
    ]);

    $file = UploadedFile::fake()->createWithContent('vouchers.csv', $content);

    $this->actingAs($this->admin)
        ->post('/admin/vouchers/bulk', [
            'product_id' => $this->product->id,
            'file' => $file,
            'city_ids' => [$this->city->id],
        ])
        ->assertSessionHasErrors(['file' => 'Voucher dengan nomor seri berikut sudah pernah ada di inventori: 300338120354.']);

    expect(Voucher::query()->count())->toBe(1);
});

test('bulk import rejects batch if file contains duplicate serial numbers', function () {
    $content = implode("\n", [
        'serial_number,hrn',
        '300338120356,71125613431848001',
        '300338120356,71125613431848002',
    ]);

    $file = UploadedFile::fake()->createWithContent('vouchers.csv', $content);

    $this->actingAs($this->admin)
        ->post('/admin/vouchers/bulk', [
            'product_id' => $this->product->id,
            'file' => $file,
            'city_ids' => [$this->city->id],
        ])
        ->assertSessionHasErrors(['file' => 'Terdapat nomor seri yang terduplikasi di dalam data import: 300338120356.']);

    expect(Voucher::query()->count())->toBe(0);
});

test('bulk import rejects a file without valid rows', function () {
    $file = UploadedFile::fake()->createWithContent('vouchers.csv', "header\nfoo");

    $this->actingAs($this->admin)
        ->post('/admin/vouchers/bulk', [
            'product_id' => $this->product->id,
            'file' => $file,
            'city_ids' => [$this->city->id],
        ])
        ->assertSessionHasErrors('file');
});

test('bulk import requires a file or rows', function () {
    $this->actingAs($this->admin)
        ->post('/admin/vouchers/bulk', [
            'product_id' => $this->product->id,
            'city_ids' => [$this->city->id],
        ])
        ->assertSessionHasErrors('file');
});

test('super admin bulk import requires city_ids', function () {
    $content = implode("\n", [
        'serial_number,hrn',
        '300338120354,71125613431848001',
    ]);

    $file = UploadedFile::fake()->createWithContent('vouchers.csv', $content);

    $this->actingAs($this->admin)
        ->post('/admin/vouchers/bulk', [
            'product_id' => $this->product->id,
            'file' => $file,
        ])
        ->assertSessionHasErrors('city_ids');
});

test('super admin sees is_super_admin, products, and cities props on bulk page', function () {
    $province = Province::create(['code' => '32', 'name' => 'Jawa Barat']);
    City::create(['province_id' => $province->id, 'province_code' => '32', 'code' => '32.01', 'name' => 'Bogor']);

    $this->actingAs($this->admin)
        ->get('/admin/vouchers/bulk')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/vouchers/Bulk')
            ->where('is_super_admin', true)
            ->has('cities', 2)
            ->has('products', 1)
        );
});

test('super admin bulk import applies multiple cities to all imported vouchers', function () {
    $province = Province::create(['code' => '11', 'name' => 'Aceh']);
    $cityA = City::create(['province_id' => $province->id, 'province_code' => '11', 'code' => '11.01', 'name' => 'Aceh Selatan']);
    $cityB = City::create(['province_id' => $province->id, 'province_code' => '11', 'code' => '11.02', 'name' => 'Aceh Singkil']);

    $content = implode("\n", [
        'serial_number,hrn',
        '300338120354,71125613431848001',
        '300338120355,71125613431848002',
    ]);

    $file = UploadedFile::fake()->createWithContent('vouchers.csv', $content);

    $this->actingAs($this->admin)
        ->post('/admin/vouchers/bulk', [
            'product_id' => $this->product->id,
            'file' => $file,
            'city_ids' => [$cityA->id, $cityB->id],
        ])
        ->assertRedirect('/admin/vouchers/bulk');

    expect(Voucher::query()->count())->toBe(2);

    $vouchers = Voucher::with('cities')->get();
    foreach ($vouchers as $voucher) {
        expect($voucher->product_id)->toBe($this->product->id)
            ->and($voucher->cities->pluck('id')->all())->toEqualCanonicalizing([$cityA->id, $cityB->id]);
    }
});

test('bulk import rows from OCR attach all vouchers directly to the chosen catalog product without creating extra products', function () {
    $rows = [
        [
            'serial_number' => '300338120354',
            'hrn' => '71125613431848001',
        ],
        [
            'serial_number' => '300338120355',
            'hrn' => '71125613431848002',
        ],
        [
            'serial_number' => '300338120356',
            'hrn' => '71125613431848003',
        ],
    ];

    $this->actingAs($this->admin)
        ->post('/admin/vouchers/bulk', [
            'product_id' => $this->product->id,
            'rows' => $rows,
            'city_ids' => [$this->city->id],
        ])
        ->assertRedirect('/admin/vouchers/bulk');

    expect(Voucher::query()->count())->toBe(3)
        ->and(Product::query()->count())->toBe(1)
        ->and($this->product->vouchers()->count())->toBe(3);
});
