<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ChangePasswordRequest;
use App\Http\Requests\Api\UpdateOutletProfileRequest;
use App\Http\Requests\Api\UpdateRefundMethodRequest;
use App\Models\OutletProfile;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Outlet profile endpoints for the mobile application.
 *
 * Every mobile login is treated as an outlet; the profile (outlet name,
 * WhatsApp number and full administrative address) is mandatory before the
 * customer can browse or order.
 */
class OutletProfileController extends Controller
{
    /**
     * Return the authenticated user's outlet profile, if any.
     */
    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'success' => true,
            'data' => $this->present($user->outletProfile, $user),
        ]);
    }

    /**
     * Create or update the authenticated user's outlet profile.
     */
    public function update(UpdateOutletProfileRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();

        $profile = OutletProfile::query()->updateOrCreate(
            ['user_id' => $user->id],
            $validated,
        );

        $user->update([
            'province_id' => $validated['province_id'],
            'city_id' => $validated['city_id'],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Profil outlet berhasil disimpan.',
            'data' => $this->present($profile, $user),
        ]);
    }

    /**
     * Save or update only the authenticated outlet's refund destination.
     */
    public function updateRefund(UpdateRefundMethodRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $profile = $user->outletProfile;

        if ($profile === null) {
            return response()->json([
                'success' => false,
                'message' => 'Lengkapi profil outlet terlebih dahulu sebelum mengatur metode refund.',
            ], 422);
        }

        $profile->update($request->validated());
        $profile->refresh();

        return response()->json([
            'success' => true,
            'message' => 'Metode refund berhasil disimpan.',
            'data' => $this->present($profile, $user),
        ]);
    }

    /**
     * Shape an outlet profile (or lack thereof) for the mobile client.
     *
     * @return array<string, mixed>
     */
    protected function present(?OutletProfile $profile, User $user): array
    {
        if ($profile === null) {
            return [
                'profile_completed' => false,
                'outlet_completed' => false,
                'refund_completed' => false,
                'outlet_id' => null,
                'outlet_name' => null,
                'whatsapp' => null,
                'province_id' => null,
                'province' => null,
                'city_id' => null,
                'city' => null,
                'district_id' => null,
                'district' => null,
                'village_id' => null,
                'village' => null,
                'address' => null,
                'refund_type' => null,
                'refund_provider' => null,
                'refund_account_number' => null,
                'refund_account_name' => null,
            ];
        }

        $profile->loadMissing(['province', 'city', 'district', 'village']);
        $refundCompleted = $profile->hasRefundMethod();

        return [
            'profile_completed' => $refundCompleted,
            'outlet_completed' => true,
            'refund_completed' => $refundCompleted,
            'outlet_id' => $profile->outlet_id,
            'outlet_name' => $profile->outlet_name,
            'whatsapp' => $profile->whatsapp,
            'province_id' => $profile->province_id,
            'province' => $profile->province?->name,
            'city_id' => $profile->city_id,
            'city' => $profile->city?->name,
            'district_id' => $profile->district_id,
            'district' => $profile->district?->name,
            'village_id' => $profile->village_id,
            'village' => $profile->village?->name,
            'address' => $profile->address,
            'refund_type' => $profile->refund_type?->value,
            'refund_provider' => $profile->refund_provider,
            'refund_account_number' => $profile->refund_account_number,
            'refund_account_name' => $profile->refund_account_name,
        ];
    }

    /**
     * Change password for the currently authenticated outlet user.
     */
    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! Hash::check((string) $request->validated('current_password'), (string) $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Password saat ini tidak sesuai.',
            ], 422);
        }

        $user->forceFill([
            'password' => Hash::make((string) $request->validated('new_password')),
        ])->save();

        return response()->json([
            'success' => true,
            'message' => 'Password berhasil diperbarui.',
        ]);
    }
}
