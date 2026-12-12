<?php

namespace App\Http\Requests\Admin;

use App\Services\PresentationService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The multiple a tenant's unit prices derived from a box price are rounded
 * up to (optional "presentations" module), set from the super-admin panel.
 * The `super_admin` route middleware already gates who may send it.
 */
class UpdateUnitPriceRoundingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'rounding' => ['nullable', 'integer', Rule::in(PresentationService::ROUNDINGS)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'rounding.in' => 'Elige sin redondeo, 10, 50 o 100.',
            'rounding.integer' => 'Elige sin redondeo, 10, 50 o 100.',
        ];
    }
}
