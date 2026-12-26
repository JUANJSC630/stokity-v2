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
        return true;
    }

    /**
     * The code is what cash reports group by, so it is stored lowercase with underscores instead of spaces.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code'))) {
            $this->merge(['code' => PaymentMethodGroup::normalizeCode($this->input('code'))]);
        }
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        $unique = Rule::unique('payment_methods', 'code')
            ->where(fn ($q) => $q->where('tenant_id', app(TenantManager::class)->id()));

        if ($this->route('payment_method')) {
            $unique->ignore($this->route('payment_method')->id);
        }

        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:50', 'regex:/^[a-z0-9_]+$/', $unique],
            'description' => ['nullable', 'string'],
            'is_active' => ['boolean'],
            'sort_order' => ['integer', 'min:0'],
        ];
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
