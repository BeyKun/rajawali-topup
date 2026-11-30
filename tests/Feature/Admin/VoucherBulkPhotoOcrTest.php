<?php

use App\Jobs\ValidateVoucherBatchJob;
use App\Models\City;
use App\Models\Product;
use App\Models\Province;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

it('accepts bulk voucher import from scanned rows array', function () {
    Queue::fake();

    $admin = User::factory()->admin()->create();
    $product = Product::factory()->create(['is_active' => true]);
    $province = Province::create(['code' => '11', 'name' => 'Aceh']);
    $city = City::create(['province_id' => $province->id, 'province_code' => '11', 'code' => '11.01', 'name' => 'Aceh Selatan']);

    $response = $this->actingAs($admin)
        ->post(route('admin.vouchers.bulk.store'), [
            'product_id' => $product->id,
            'city_ids' => [$city->id],
            'rows' => [
                [
                    'serial_number' => '3003 3812 0354 186',
                    'hrn' => '71125 61343 18480 01',
                ],
                [
                    'serial_number' => '3003 3812 0355 869',
                    'hrn' => '29225 31740 18486 13',
                ],
            ],
        ]);

    $response->assertRedirect(route('admin.vouchers.bulk'));

    Queue::assertPushed(ValidateVoucherBatchJob::class, function (ValidateVoucherBatchJob $job) use ($product) {
        return count($job->rows) === 2
            && $job->productId === $product->id
            && $job->rows[0]['serial_number'] === '300338120354'
            && $job->rows[0]['hrn'] === '71125613431848001';
    });
});
