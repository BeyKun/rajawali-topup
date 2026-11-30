<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $outlet = $this->outletProfile;
        $outletCompleted = $outlet !== null;
        $refundCompleted = $outlet !== null && $outlet->hasRefundMethod();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'avatar_url' => $this->avatar_url,
            'profile_completed' => $outletCompleted && $refundCompleted,
            'outlet_completed' => $outletCompleted,
            'refund_completed' => $refundCompleted,
            'outlet_id' => $outlet?->outlet_id,
            'outlet_name' => $outlet?->outlet_name,
            'whatsapp' => $outlet?->whatsapp,
            'province' => $outlet?->province?->name,
            'city' => $outlet?->city?->name,
            'district' => $outlet?->district?->name,
            'village' => $outlet?->village?->name,
            'address' => $outlet?->address,
            'refund_type' => $outlet?->refund_type?->value,
            'refund_provider' => $outlet?->refund_provider,
            'refund_account_number' => $outlet?->refund_account_number,
            'refund_account_name' => $outlet?->refund_account_name,
        ];
    }
}
