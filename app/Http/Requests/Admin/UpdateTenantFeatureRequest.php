<?php

namespace App\Http\Requests\Admin;

use App\Enums\FeatureModule;
use App\Models\Tenant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * One optional-module switch on a tenant, from the super-admin panel. The
 * `super_admin` route middleware already gates who may send it.
 */
class UpdateTenantFeatureRequest extends FormRequest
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
            'key' => ['required', 'string', Rule::in(FeatureModule::releasedKeys())],
            'enabled' => ['required', 'boolean'],
        ];
    }

    /**
     * An option can only be switched on while its module is on.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty() || ! $this->boolean('enabled')) {
                    return;
                }

                [$module, $option] = array_pad(explode('.', (string) $this->input('key'), 2), 2, null);

                /** @var Tenant $tenant */
                $tenant = $this->route('tenant');

                if ($option !== null && ! $tenant->hasFeature($module)) {
                    $validator->errors()->add('key', 'Primero activa el módulo para poder activar esta opción.');
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'key.required' => 'Indica qué módulo quieres cambiar.',
            'key.in' => 'Ese módulo no existe o todavía no está disponible.',
            'enabled.required' => 'Indica si el módulo queda activo o inactivo.',
            'enabled.boolean' => 'El estado del módulo no es válido.',
        ];
    }
}
