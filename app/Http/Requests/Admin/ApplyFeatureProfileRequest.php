<?php

namespace App\Http\Requests\Admin;

use App\Enums\FeatureProfile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Applies a FeatureProfile shortcut to a tenant from the super-admin panel.
 * The `super_admin` route middleware already gates who may send it.
 */
class ApplyFeatureProfileRequest extends FormRequest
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
            'profile' => ['required', 'string', Rule::enum(FeatureProfile::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'profile.required' => 'Elige un perfil.',
            'profile.enum' => 'Ese perfil no existe.',
        ];
    }
}
