<?php

namespace App\Http\Requests;

use App\Models\BatchMovement;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Writing units off one lot (optional "batches" module, option
 * "write_off"). The route middleware already checks the option and the
 * batches.write_off permission; the controller checks the lot's units.
 */
class WriteOffBatchRequest extends FormRequest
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
            'quantity' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', Rule::in(array_keys(BatchMovement::REASONS))],
            'destination' => ['required', 'string', Rule::in(array_keys(BatchMovement::DESTINATIONS))],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'quantity.required' => 'Indica cuántas unidades das de baja.',
            'quantity.integer' => 'La cantidad debe ser un número entero.',
            'quantity.min' => 'Da de baja al menos una unidad.',
            'reason.required' => 'Elige el motivo de la baja.',
            'reason.in' => 'Elige un motivo de la lista.',
            'destination.required' => 'Elige a dónde van las unidades.',
            'destination.in' => 'Elige un destino de la lista.',
            'notes.max' => 'La nota no puede pasar de :max caracteres.',
        ];
    }
}
