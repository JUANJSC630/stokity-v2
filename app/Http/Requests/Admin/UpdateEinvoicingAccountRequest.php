<?php

namespace App\Http\Requests\Admin;

use App\Enums\VatTreatment;
use App\Models\EinvoicingAccount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The Factus account of a business (optional "einvoicing" module), set by the super admin. A credential left blank
 * keeps the stored one: the stored values are never sent back to the page. Going to production needs the explicit
 * confirmation, because from then on every invoice is a real fiscal document.
 */
class UpdateEinvoicingAccountRequest extends FormRequest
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
            'environment' => ['required', Rule::in(EinvoicingAccount::ENVIRONMENTS)],
            'confirm_production' => ['nullable', 'boolean'],
            'client_id' => ['nullable', 'string', 'max:255'],
            'client_secret' => ['nullable', 'string', 'max:255'],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:255'],
            'mode' => ['nullable', Rule::in(EinvoicingAccount::MODES)],
            'confirm_automatic' => ['nullable', 'boolean'],
            'is_vat_responsible' => ['required', 'boolean'],
            'zero_rate_vat' => ['nullable', Rule::in(VatTreatment::atZeroRate())],
            'credit_note_range_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function after(): array
    {
        return [function ($validator) {
            if ($this->input('environment') === 'production' && ! $this->boolean('confirm_production')) {
                $validator->errors()->add('confirm_production', 'Confirma que en producción cada factura es un documento fiscal real.');
            }

            $switchingToAutomatic = $this->input('mode') === 'automatic' && EinvoicingAccount::query()->first()?->mode !== 'automatic';
            if ($switchingToAutomatic && ! $this->boolean('confirm_automatic')) {
                $validator->errors()->add('confirm_automatic', 'Confirma que desde ahora se facturará sola cada venta nueva.');
            }
        }];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'environment.in' => 'Elige sandbox o producción.',
            'credit_note_range_id.integer' => 'El rango de notas crédito no es válido.',
        ];
    }
}
