<?php

namespace App\Http\Requests\Api;

use App\Enums\RefundType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class UpdateRefundMethodRequest extends ApiFormRequest
{
    /**
     * Prepare inputs before validation (trim whitespace & strip non-digits from account number).
     */
    protected function prepareForValidation(): void
    {
        $merge = [];

        if ($this->has('refund_type')) {
            $merge['refund_type'] = strtolower(trim((string) $this->input('refund_type')));
        }

        if ($this->has('refund_provider')) {
            $merge['refund_provider'] = trim((string) $this->input('refund_provider'));
        }

        if ($this->has('refund_account_number')) {
            $merge['refund_account_number'] = preg_replace('/\D+/', '', (string) $this->input('refund_account_number')) ?? '';
        }

        if ($this->has('refund_account_name')) {
            $merge['refund_account_name'] = trim((string) $this->input('refund_account_name'));
        }

        $this->merge($merge);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $isEWallet = $this->input('refund_type') === RefundType::EWallet->value;

        return [
            'refund_type' => ['required', 'string', Rule::enum(RefundType::class)],
            'refund_provider' => $isEWallet
                ? ['required', 'string', Rule::in(RefundType::ewalletProviders())]
                : ['required', 'string', 'max:100'],
            'refund_account_number' => ['required', 'string', 'regex:/^[0-9]+$/', 'min:5', 'max:50'],
            'refund_account_name' => ['required', 'string', 'max:150'],
        ];
    }

    /**
     * Get custom validation messages in Bahasa Indonesia.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'refund_type.required' => 'Jenis metode refund wajib dipilih.',
            'refund_type.enum' => 'Jenis metode refund harus E-Wallet atau Rekening Bank.',
            'refund_provider.required' => 'Pilihan E-Wallet atau nama bank wajib diisi.',
            'refund_provider.in' => 'Pilihan E-Wallet harus salah satu dari: Dana, ShopeePay, GoPay, atau OVO.',
            'refund_provider.max' => 'Nama bank maksimal 100 karakter.',
            'refund_account_number.required' => 'Nomor rekening atau nomor E-Wallet wajib diisi.',
            'refund_account_number.regex' => 'Nomor rekening atau nomor E-Wallet hanya boleh berisi angka.',
            'refund_account_number.min' => 'Nomor rekening atau nomor E-Wallet minimal 5 digit.',
            'refund_account_number.max' => 'Nomor rekening atau nomor E-Wallet maksimal 50 digit.',
            'refund_account_name.required' => 'Nama pemilik rekening atau akun E-Wallet wajib diisi.',
            'refund_account_name.max' => 'Nama pemilik maksimal 150 karakter.',
        ];
    }
}
