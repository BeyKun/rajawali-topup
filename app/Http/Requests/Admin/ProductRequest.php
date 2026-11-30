<?php

namespace App\Http\Requests\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ProductRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return (bool) $this->user()?->isSuperAdmin();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'quota_description' => ['required', 'string', 'max:1000'],
            'validity_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'region' => ['nullable', 'string', 'max:100'],
            'hpp_price' => ['required', 'numeric', 'gt:0'],
            'margin_percentage' => ['nullable', 'numeric', 'min:0'],
            'is_active' => ['required', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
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
            'name.required' => 'Nama paket wajib diisi.',
            'name.max' => 'Nama paket maksimal 150 karakter.',
            'quota_description.required' => 'Deskripsi kuota wajib diisi.',
            'quota_description.max' => 'Deskripsi kuota maksimal 1000 karakter.',
            'validity_days.required' => 'Masa aktif wajib diisi.',
            'validity_days.integer' => 'Masa aktif harus berupa angka bulat (hari).',
            'validity_days.min' => 'Masa aktif minimal 1 hari.',
            'region.max' => 'Wilayah maksimal 100 karakter.',
            'hpp_price.required' => 'Harga dasar wajib diisi.',
            'hpp_price.numeric' => 'Harga dasar harus berupa angka.',
            'hpp_price.gt' => 'Harga dasar harus lebih dari 0.',
            'margin_percentage.numeric' => 'Persentase margin harus berupa angka.',
            'margin_percentage.min' => 'Persentase margin tidak boleh negatif.',
            'is_active.required' => 'Status paket wajib dipilih.',
            'sort_order.integer' => 'Urutan harus berupa angka bulat.',
            'sort_order.min' => 'Urutan tidak boleh negatif.',
        ];
    }
}
