<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The date range of Reportes and Finanzas: each end must be a real date and the last day cannot come
 * before the first one.
 */
class DateRangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', Rule::when($this->filled('date_from'), ['after_or_equal:date_from'])],
        ];
    }

    /**
     * Sends the user back to the page they came from, or to the screen of the report that asked, never to «/».
     */
    protected function getRedirectUrl(): string
    {
        $screen = $this->routeIs('finances.*') ? route('finances.summary') : route('reports.index');
        $previous = url()->previous($screen);

        return str_contains($previous, '/export/') ? $screen : $previous;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'date_from.date_format' => 'La fecha inicial no es válida (usa el formato AAAA-MM-DD).',
            'date_to.date_format' => 'La fecha final no es válida (usa el formato AAAA-MM-DD).',
            'date_to.after_or_equal' => 'La fecha final no puede ser anterior a la fecha inicial.',
        ];
    }
}
