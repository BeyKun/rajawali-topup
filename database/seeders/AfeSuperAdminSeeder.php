<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class AfeSuperAdminSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the AFE Super Admin dashboard account.
     */
    public function run(): void
    {
        $email = env('SEED_AFE_SUPER_ADMIN_EMAIL', 'admin@afedigi.com');
        $name = env('SEED_AFE_SUPER_ADMIN_NAME', 'Super Admin AFE');
        $password = env('SEED_AFE_SUPER_ADMIN_PASSWORD', '@FeXR4jaWl1!');

        $user = User::query()->firstOrNew(['email' => $email]);

        $user->name = $name;
        $user->role = UserRole::SuperAdmin;
        $user->email_verified_at = $user->email_verified_at ?? now();

        if (! $user->exists) {
            $user->password = $password;
        }

        $user->save();
    }
}
