<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * An expiry traffic-light rule (optional "batches" module) set from the
 * super-admin panel: the business rule, or one supplier's. The `super_admin`
 * route middleware already gates who may send it.
 */
class UpdateExpiryThresholdRequest extends FormRequest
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
        $forSupplier = $this->route('supplier') !== null;

        return [
            // A supplier rule may leave red/yellow empty to use the business rule.
            'red_days' => [$forSupplier ? 'nullable' : 'required', 'integer', 'min:1', 'max:730'],
            // Only compared with red when red is given: a supplier rule may set
            // yellow alone and inherit red from the business rule.
            'yellow_days' => [$forSupplier ? 'nullable' : 'required', 'integer', 'min:1', 'max:1095', ...($this->filled('red_days') ? ['gte:red_days'] : [])],
            'return_days' => [$forSupplier ? 'nullable' : 'prohibited', 'integer', 'min:0', 'max:730'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'red_days.required' => 'Indica hasta cuántos días antes de vencer un lote está en rojo.',
            'yellow_days.required' => 'Indica hasta cuántos días antes de vencer un lote está en amarillo.',
            'yellow_days.gte' => 'El amarillo debe durar al menos tanto como el rojo.',
            '*.integer' => 'Escribe un número entero de días.',
            '*.min' => 'El número de días no puede ser menor que :min.',
            '*.max' => 'El número de días no puede ser mayor que :max.',
            'return_days.prohibited' => 'El plazo de devolución se define por proveedor.',
        ];
    }
}
