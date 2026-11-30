<?php

namespace App\Http\Requests\Admin;

use App\Enums\VoucherStatus;
use App\Models\Voucher;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class VoucherUpdateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Prepare the data for validation.
     */
    protected function prepareForValidation(): void
    {
        $serial = preg_replace('/\D/', '', (string) $this->input('serial_number'));
        if (strlen($serial) > 12) {
            $serial = substr($serial, 0, 12);
        }

        $data = [
            'serial_number' => $serial,
        ];

        if ($this->filled('hrn')) {
            $data['hrn'] = preg_replace('/\s+/', '', (string) $this->input('hrn'));
        }

        $this->merge($data);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var Voucher|null $voucher */
        $voucher = $this->route('voucher');
        $voucherId = $voucher instanceof Voucher ? $voucher->id : $voucher;

        return [
            'product_id' => [
                'required',
                'integer',
                Rule::exists('products', 'id')->whereNull('deleted_at'),
            ],
            'serial_number' => [
                'required',
                'string',
                'digits:12',
                Rule::unique('vouchers', 'serial_number')->ignore($voucherId),
            ],
            'hrn' => ['nullable', 'string', 'digits_between:14,20'],
            'status' => ['required', 'string', Rule::enum(VoucherStatus::class)],
            'city_ids' => ['nullable', 'array'],
            'city_ids.*' => ['integer', 'exists:cities,id'],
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
            'product_id.required' => 'Katalog paket wajib dipilih.',
            'product_id.exists' => 'Katalog paket yang dipilih tidak ditemukan.',
            'serial_number.required' => 'Serial number wajib diisi.',
            'serial_number.digits' => 'Serial number harus terdiri dari 12 digit angka.',
            'serial_number.digits_between' => 'Serial number harus terdiri dari 12 digit angka.',
            'serial_number.unique' => 'Serial number ini sudah digunakan oleh voucher lain.',
            'hrn.digits' => 'HRN harus terdiri dari 14 hingga 20 digit angka.',
            'hrn.digits_between' => 'HRN harus terdiri dari 14 hingga 20 digit angka.',
            'status.required' => 'Status voucher wajib dipilih.',
            'status.enum' => 'Status voucher tidak valid.',
            'city_ids.array' => 'Format pilihan wilayah tidak valid.',
            'city_ids.*.exists' => 'Wilayah yang dipilih tidak valid.',
        ];
    }
}
