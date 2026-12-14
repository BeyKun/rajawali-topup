<?php

namespace App\Http\Requests;

use App\Rules\PowCaptcha;
use Illuminate\Validation\Rule;
use Laravel\Fortify\Http\Requests\LoginRequest as FortifyLoginRequest;

class LoginRequest extends FortifyLoginRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules()
    {
        $honeypot = (string) config('captcha.honeypot_field', 'website_url');

        return [
            ...parent::rules(),
            $honeypot => ['nullable', 'max:0'],
            'captcha_payload' => [
                Rule::requiredIf(fn () => (bool) config('captcha.enabled', true)),
                'nullable',
                'string',
                new PowCaptcha,
            ],
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        $honeypot = (string) config('captcha.honeypot_field', 'website_url');

        return [
            'captcha_payload.required' => 'Verifikasi keamanan sedang disiapkan. Silakan coba lagi.',
            "{$honeypot}.max" => 'Permintaan tidak valid.',
        ];
    }
}
