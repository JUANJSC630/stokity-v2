<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The invoice numbering range each branch of a business uses (a DIAN range holds one prefix and one sequence).
 */
class UpdateEinvoicingBranchesRequest extends FormRequest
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
            'ranges' => ['required', 'array'],
            'ranges.*' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
