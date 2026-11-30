<?php

namespace App\Models;

use App\Enums\RefundType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string|null $outlet_id
 * @property string $outlet_name
 * @property string $whatsapp
 * @property int $province_id
 * @property int $city_id
 * @property int $district_id
 * @property int $village_id
 * @property string $address
 * @property RefundType|null $refund_type
 * @property string|null $refund_provider
 * @property string|null $refund_account_number
 * @property string|null $refund_account_name
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'user_id',
    'outlet_id',
    'outlet_name',
    'whatsapp',
    'province_id',
    'city_id',
    'district_id',
    'village_id',
    'address',
    'refund_type',
    'refund_provider',
    'refund_account_number',
    'refund_account_name',
])]
class OutletProfile extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'refund_type' => RefundType::class,
        ];
    }

    /**
     * Whether the outlet has registered a complete refund destination.
     */
    public function hasRefundMethod(): bool
    {
        return $this->refund_type !== null
            && filled($this->refund_provider)
            && filled($this->refund_account_number)
            && filled($this->refund_account_name);
    }
    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Province, $this>
     */
    public function province(): BelongsTo
    {
        return $this->belongsTo(Province::class);
    }

    /**
     * @return BelongsTo<City, $this>
     */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /**
     * @return BelongsTo<District, $this>
     */
    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }

    /**
     * @return BelongsTo<Village, $this>
     */
    public function village(): BelongsTo
    {
        return $this->belongsTo(Village::class);
    }
}
