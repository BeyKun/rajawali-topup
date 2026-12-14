<?php

use App\Models\User;
use App\Services\Security\PowCaptchaService;

/**
 * Solve a challenge returned by PowCaptchaService (used in tests with small maxnumber).
 *
 * @param  array{algorithm: string, challenge: string, maxnumber: int, salt: string, signature: string, expires: int}  $challenge
 */
function solvePowChallenge(array $challenge): string
{
    for ($n = 0; $n <= $challenge['maxnumber']; $n++) {
        if (hash_equals($challenge['challenge'], hash('sha256', $challenge['salt'].(string) $n))) {
            return base64_encode((string) json_encode([
                'algorithm' => $challenge['algorithm'],
                'challenge' => $challenge['challenge'],
                'number' => $n,
                'salt' => $challenge['salt'],
                'signature' => $challenge['signature'],
            ]));
        }
    }

    throw new RuntimeException('Unable to solve test PoW challenge.');
}

test('captcha challenge endpoint returns a valid ALTCHA-compatible PoW challenge with no-store header', function () {
    $response = $this->getJson('/captcha/challenge');

    $response->assertOk()
        ->assertJsonStructure(['algorithm', 'challenge', 'maxnumber', 'salt', 'signature', 'expires'])
        ->assertJsonPath('algorithm', PowCaptchaService::ALGORITHM);

    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');
});

test('login rejects missing or invalid ALTCHA payload when captcha is enabled', function () {
    config(['captcha.enabled' => true]);

    $admin = User::factory()->admin()->create([
        'email' => 'admin-pow@example.com',
        'password' => 'secret123',
    ]);

    // Missing captcha_payload
    $this->post('/login', [
        'email' => $admin->email,
        'password' => 'secret123',
    ])->assertSessionHasErrors('captcha_payload');

    $this->assertGuest();

    // Tampered captcha_payload
    $this->post('/login', [
        'email' => $admin->email,
        'password' => 'secret123',
        'captcha_payload' => base64_encode((string) json_encode([
            'algorithm' => 'SHA-256',
            'challenge' => str_repeat('a', 64),
            'number' => 1,
            'salt' => 'abc?expires='.now()->addMinutes(5)->timestamp,
            'signature' => str_repeat('b', 64),
        ])),
    ])->assertSessionHasErrors('captcha_payload');

    $this->assertGuest();
});

test('login rejects non-empty honeypot field', function () {
    config(['captcha.enabled' => true, 'captcha.max_number' => 1000]);

    $admin = User::factory()->admin()->create([
        'email' => 'admin-honeypot@example.com',
        'password' => 'secret123',
    ]);

    $challenge = app(PowCaptchaService::class)->createChallenge(1000);
    $payload = solvePowChallenge($challenge);

    $this->post('/login', [
        'email' => $admin->email,
        'password' => 'secret123',
        'website_url' => 'https://spam-bot.example',
        'captcha_payload' => $payload,
    ])->assertSessionHasErrors('website_url');

    $this->assertGuest();
});

test('login succeeds with valid solved ALTCHA payload and blocks replay of the same payload', function () {
    config(['captcha.enabled' => true, 'captcha.max_number' => 1000]);

    $admin = User::factory()->admin()->create([
        'email' => 'admin-valid-pow@example.com',
        'password' => 'secret123',
    ]);

    $challenge = app(PowCaptchaService::class)->createChallenge(1000);
    $payload = solvePowChallenge($challenge);

    // First login with valid solved payload succeeds
    $this->post('/login', [
        'email' => $admin->email,
        'password' => 'secret123',
        'captcha_payload' => $payload,
    ])->assertRedirect();

    $this->assertAuthenticatedAs($admin);

    // Log out and try replaying the exact same payload -> must be rejected
    $this->post('/logout');
    $this->assertGuest();

    $this->post('/login', [
        'email' => $admin->email,
        'password' => 'secret123',
        'captcha_payload' => $payload,
    ])->assertSessionHasErrors('captcha_payload');

    $this->assertGuest();
});
