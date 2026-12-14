<?php

namespace App\Services\Security;

use Illuminate\Support\Facades\Cache;

class PowCaptchaService
{
    public const ALGORITHM = 'SHA-256';

    /**
     * Generate a fresh HMAC-signed SHA-256 Proof-of-Work challenge.
     *
     * @return array{algorithm: string, challenge: string, maxnumber: int, salt: string, signature: string, expires: int}
     */
    public function createChallenge(?int $maxNumber = null, ?int $ttlSeconds = null): array
    {
        $max = max(1000, $maxNumber ?? (int) config('captcha.max_number', 60000));
        $ttl = max(30, $ttlSeconds ?? (int) config('captcha.ttl_seconds', 300));
        $expires = now()->addSeconds($ttl)->timestamp;

        $salt = bin2hex(random_bytes(12)).'?expires='.$expires;
        $secretNumber = random_int(0, $max);
        $challenge = hash('sha256', $salt.$secretNumber);
        $signature = hash_hmac('sha256', $challenge, $this->hmacKey());

        return [
            'algorithm' => self::ALGORITHM,
            'challenge' => $challenge,
            'maxnumber' => $max,
            'salt' => $salt,
            'signature' => $signature,
            'expires' => $expires,
        ];
    }

    /**
     * Verify a base64-encoded JSON PoW payload and enforce single-use anti-replay.
     */
    public function verifyPayload(?string $encodedPayload): bool
    {
        if (! is_string($encodedPayload) || trim($encodedPayload) === '') {
            return false;
        }

        $decodedJson = base64_decode($encodedPayload, true);
        if (! is_string($decodedJson) || $decodedJson === '') {
            return false;
        }

        $payload = json_decode($decodedJson, true);
        if (! is_array($payload)) {
            return false;
        }

        $algorithm = $payload['algorithm'] ?? null;
        $challenge = $payload['challenge'] ?? null;
        $number = $payload['number'] ?? null;
        $salt = $payload['salt'] ?? null;
        $signature = $payload['signature'] ?? null;

        if (
            $algorithm !== self::ALGORITHM
            || ! is_string($challenge) || $challenge === ''
            || (! is_int($number) && ! (is_string($number) && ctype_digit($number)))
            || ! is_string($salt) || $salt === ''
            || ! is_string($signature) || $signature === ''
        ) {
            return false;
        }

        $expires = $this->extractExpiry($salt);
        if ($expires === null || $expires < now()->timestamp) {
            return false;
        }

        $expectedSignature = hash_hmac('sha256', $challenge, $this->hmacKey());
        if (! hash_equals($expectedSignature, $signature)) {
            return false;
        }

        $expectedChallenge = hash('sha256', $salt.(string) $number);
        if (! hash_equals($expectedChallenge, $challenge)) {
            return false;
        }

        // Single-use anti-replay protection: reject if this challenge was already consumed.
        $replayKey = 'pow_captcha_used:'.hash('sha256', $salt.'|'.$challenge);
        $remainingSeconds = max(1, $expires - now()->timestamp);

        return Cache::add($replayKey, true, now()->addSeconds($remainingSeconds));
    }

    /**
     * Resolve the signing key, falling back to APP_KEY.
     */
    private function hmacKey(): string
    {
        $configured = (string) (config('captcha.hmac_key') ?? '');

        if ($configured !== '') {
            return $configured;
        }

        return (string) config('app.key', 'rajawali-topup-pow-captcha-fallback-key');
    }

    /**
     * Parse the UNIX expiry timestamp embedded in the challenge salt.
     */
    private function extractExpiry(string $salt): ?int
    {
        $query = parse_url($salt, PHP_URL_QUERY);
        if (! is_string($query) || $query === '') {
            return null;
        }

        parse_str($query, $params);
        $expires = $params['expires'] ?? null;

        if (! is_string($expires) || ! ctype_digit($expires)) {
            return null;
        }

        return (int) $expires;
    }
}
