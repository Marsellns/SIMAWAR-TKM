<?php

namespace App\Http\Requests;

use App\Models\PoHq;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePoHqRequest extends FormRequest
{
    /**
     * Mutasi PO hanya untuk role admin (lapis kedua setelah middleware route).
     */
    public function authorize(): bool
    {
        return $this->user()?->hasRole('admin') ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'po_number' => [
                'required', 'string', 'max:100',
                Rule::unique('po_hq', 'po_number')->ignore($this->route('po_hq')),
            ],
            'agreement_number' => ['nullable', 'string', 'max:100'],
            'vendor_name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'expense_type' => ['nullable', 'in:'.implode(',', PoHq::EXPENSE_TYPES)],
            'status' => ['required', 'in:'.implode(',', PoHq::STATUSES)],
            'location' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'po_number.required' => 'PO Number is required.',
            'po_number.unique' => 'PO Number is already used by another row.',
            'vendor_name.required' => 'Vendor Name is required.',
            'expense_type.in' => 'Expense type must be either Capex or Opex.',
            'status.required' => 'Status is required.',
            'status.in' => 'Unknown status.',
        ];
    }
}
