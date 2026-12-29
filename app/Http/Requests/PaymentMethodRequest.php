<?php

namespace App\Http\Requests;

use App\Support\PaymentMethodGroup;
use App\Tenancy\TenantManager;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PaymentMethodRequest extends FormRequest
{
    public function authorize(): bool
    {
        $permission = $this->route('payment_method') ? 'payment_methods.update' : 'payment_methods.create';

        return (bool) $this->user()?->can($permission);
    }

    /**
     * The code is what cash reports group by, so a new one is stored lowercase with underscores instead of spaces.
     * A method that already exists keeps its code as long as it is not changed: past sales were saved with it.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code')) && ! $this->keepsItsCode()) {
            $this->merge(['code' => PaymentMethodGroup::normalizeCode($this->input('code'))]);
        }
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        $code = ['required', 'string', 'max:50'];

        if (! $this->keepsItsCode()) {
            $code[] = 'regex:/^[a-z0-9_]+$/';
            $code[] = Rule::unique('payment_methods', 'code')
                ->where(fn ($q) => $q->where('tenant_id', app(TenantManager::class)->id()))
                ->ignore($this->route('payment_method')?->id);
        }

        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => $code,
            'description' => ['nullable', 'string'],
            'is_active' => ['boolean'],
            'sort_order' => ['integer', 'min:0'],
        ];
    }

    private function keepsItsCode(): bool
    {
        $method = $this->route('payment_method');

        return $method !== null && $this->input('code') === $method->code;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.regex' => 'El código solo puede tener letras sin tildes, números y guion bajo.',
        ];
    }
}
