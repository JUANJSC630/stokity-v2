<?php

namespace App\Http\Requests;

use App\Models\CreditSale;
use App\Rules\TenantExists;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Opening a credit from the POS. A credit of type "agreed date" has no
 * installments to fall back on, so without its date it would never expire.
 */
class StoreCreditSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (in_array($this->input('type'), [CreditSale::TYPE_LAYAWAY, CreditSale::TYPE_HOLD], true)) {
            $this->merge(['due_date' => null]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', 'string', Rule::in([
                CreditSale::TYPE_LAYAWAY,
                CreditSale::TYPE_INSTALLMENTS,
                CreditSale::TYPE_DUE_DATE,
                CreditSale::TYPE_HOLD,
            ])],
            'client_id' => ['required', TenantExists::in('clients')],
            'branch_id' => ['required', TenantExists::in('branches')],
            'due_date' => [
                Rule::requiredIf(fn () => $this->input('type') === CreditSale::TYPE_DUE_DATE),
                'nullable',
                'date',
                'after_or_equal:today',
            ],
            'installments_count' => ['nullable', 'integer', 'min:1', 'max:60'],
            'initial_payment' => ['nullable', 'numeric', 'min:0'],
            'initial_payment_method' => ['nullable', 'string'],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', TenantExists::in('products')],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.subtotal' => ['required', 'numeric', 'min:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'due_date.required' => 'Indica la fecha límite de pago del crédito.',
            'due_date.date' => 'La fecha límite de pago no es válida.',
            'due_date.after_or_equal' => 'La fecha límite de pago no puede ser anterior a hoy.',
        ];
    }
}
