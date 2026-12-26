<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The date range of Reportes and Finanzas (only when Finanzas uses it, in the custom period): each end must be a real date and the last day cannot come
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
        if ($this->routeIs('finances.*') && $this->input('period') !== 'custom') {
            return [];
        }

        return [
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', Rule::when($this->filled('date_from'), ['after_or_equal:date_from'])],
        ];
    }

    /**
     * Back to the screen of the report that asked (its own address, without the bad dates), never to the Referer
     * and never to a download.
     */
    protected function getRedirectUrl(): string
    {
        if ($this->routeIs('finances.*')) {
            return route('finances.summary');
        }

        return str_contains($this->path(), '/export/') ? route('reports.index') : $this->url();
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
