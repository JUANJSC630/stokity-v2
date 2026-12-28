<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\BusinessSetting;
use App\Rules\UploadableImage;
use App\Services\BlobStorageService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class BusinessSettingController extends Controller
{
    public function __construct(private BlobStorageService $blob) {}

    public function edit(): Response
    {
        return Inertia::render('settings/business', [
            'business' => BusinessSetting::getSettings(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('settings.business.update'), 403, 'No tienes permisos para editar el negocio.');

        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'nit' => 'nullable|string|max:50',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:100',
            'address' => 'nullable|string|max:255',
            'social_media' => 'nullable|string|max:100',
            'currency_symbol' => 'nullable|string|max:5',
            'logo' => ['nullable', new UploadableImage],
            'logo_url' => 'nullable|url|max:500',
            'brand_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'brand_color_secondary' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'require_cash_session' => 'nullable|boolean',
            'prices_include_vat' => 'sometimes|boolean',
        ]);

        $settings = BusinessSetting::getSettings();

        if ($request->hasFile('logo')) {
            // New file upload — delete old blob and upload the new one.
            if ($settings->logo && str_starts_with($settings->logo, 'http')) {
                $this->blob->scheduleDelete($settings->logo);
            }
            $validated['logo'] = $this->blob->upload($request->file('logo'), 'settings');
        } elseif (! empty($validated['logo_url'])) {
            // The form sends the saved logo back unchanged on every save; any
            // other URL must be a blob this tenant uploaded, never a foreign one.
            if ($validated['logo_url'] !== $settings->logo && ! $this->blob->ownsUrl($validated['logo_url'])) {
                throw ValidationException::withMessages([
                    'logo_url' => 'La URL del logo debe ser una imagen subida desde Stokity.',
                ]);
            }

            $validated['logo'] = $validated['logo_url'];
        } else {
            // Neither file nor URL — keep the existing logo unchanged.
            unset($validated['logo']);
        }

        unset($validated['logo_url']);
        $settings->update($validated);

        return redirect()->back()->with('success', 'Configuración del negocio actualizada.');
    }
}
