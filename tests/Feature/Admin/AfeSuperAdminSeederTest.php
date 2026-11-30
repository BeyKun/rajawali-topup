<?php

use App\Enums\UserRole;
use App\Models\User;
use Database\Seeders\AfeSuperAdminSeeder;
use Illuminate\Support\Facades\Hash;

test('AfeSuperAdminSeeder creates super admin AFE with expected credentials and is idempotent', function () {
    $this->seed(AfeSuperAdminSeeder::class);

    $user = User::query()->where('email', 'admin@afedigi.com')->sole();

    expect($user->name)->toBe('Super Admin AFE')
        ->and($user->role)->toBe(UserRole::SuperAdmin)
        ->and($user->email_verified_at)->not->toBeNull()
        ->and(Hash::check('@FeXR4jaWl1!', $user->password))->toBeTrue();

    // Re-running seeder does not overwrite a changed password
    $user->update(['password' => 'custom-new-password']);

    $this->seed(AfeSuperAdminSeeder::class);

    $user->refresh();
    expect(User::query()->where('email', 'admin@afedigi.com')->count())->toBe(1)
        ->and(Hash::check('custom-new-password', $user->password))->toBeTrue();
});
