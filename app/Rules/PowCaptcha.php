<?php

namespace App\Rules;

use App\Services\Security\PowCaptchaService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class PowCaptcha implements ValidationRule
{
    public function __construct(
        private readonly ?PowCaptchaService $service = null,
    ) {}

    /**
     * Run the validation rule.
     *
     * @param  Closure(string): \Illuminate\Translation\PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! (bool) config('captcha.enabled', true)) {
            return;
        }

        $service = $this->service ?? app(PowCaptchaService::class);

        if (! is_string($value) || ! $service->verifyPayload($value)) {
            $fail('Verifikasi keamanan gagal atau kedaluwarsa. Silakan coba lagi.');
        }
    }
}
