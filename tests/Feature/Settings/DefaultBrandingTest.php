<?php

use App\Models\BusinessSetting;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantManager;
use Illuminate\Support\Facades\File;

const BRANDING_BLOB_HOST = 'https://abc123.public.blob.vercel-storage.com';

afterEach(fn () => app(TenantManager::class)->forget());

it('ships every default brand file referenced by the app', function (string $file) {
    expect(public_path($file))->toBeFile();
})->with([
    'stokity-icon.png',
    'favicon.ico',
    'favicon.svg',
    'apple-touch-icon.png',
]);

it('falls back to the platform icon and reports no custom logo when a tenant has none', function () {
    $settings = new BusinessSetting(['name' => 'Sin logo']);

    expect($settings->logo_url)->toBe(asset('stokity-icon.png'))
        ->and($settings->hasCustomLogo())->toBeFalse();
});

it('keeps the tenant logo untouched and reports it as custom', function () {
    $url = BRANDING_BLOB_HOST.'/stokity/t1/settings/logo.webp';
    $settings = new BusinessSetting(['name' => 'Con logo', 'logo' => $url]);

    expect($settings->logo_url)->toBe($url)
        ->and($settings->hasCustomLogo())->toBeTrue();
});

it('serves the default favicons on pages for a tenant without a logo', function () {
    $this->get('/login')
        ->assertOk()
        ->assertSee('href="/favicon.ico"', false)
        ->assertSee('href="/favicon.svg"', false)
        ->assertSee('href="/apple-touch-icon.png"', false);
});

it('uses the tenant logo as favicon when the tenant uploaded one', function () {
    $tenant = Tenant::create(['name' => 'Acme', 'slug' => 'acme', 'status' => 'active']);
    $url = BRANDING_BLOB_HOST."/stokity/t{$tenant->id}/settings/logo.webp";

    app(TenantManager::class)->runAs($tenant, function () use ($url) {
        BusinessSetting::factory()->create(['logo' => $url]);

        $html = view('app', ['page' => ['component' => 'welcome', 'props' => [], 'url' => '/', 'version' => null]])->render();

        expect($html)
            ->toContain('rel="icon" href="'.$url.'"')
            ->toContain('rel="apple-touch-icon" href="'.$url.'"')
            ->not->toContain('/favicon.ico');
    });
});

it('ignores legacy local files even when they exist on disk and falls back to the platform defaults', function () {
    $legacyFiles = [
        public_path('uploads/business/old-logo.png'),
        public_path('uploads/products/old-photo.jpg'),
        public_path('uploads/users/old-avatar.jpg'),
    ];

    foreach ($legacyFiles as $file) {
        File::ensureDirectoryExists(dirname($file));
        File::put($file, 'legacy');
    }

    try {
        $settings = new BusinessSetting(['name' => 'Legacy', 'logo' => 'old-logo.png']);
        $product = new Product(['image' => 'old-photo.jpg']);
        $user = new User(['photo' => 'old-avatar.jpg']);

        expect($settings->logo_url)->toBe(asset('stokity-icon.png'))
            ->and($settings->hasCustomLogo())->toBeFalse()
            ->and($user->uploaded_photo_url)->toBeNull()
            ->and($user->photo_url)->toBe(asset('stokity-icon.png'))
            ->and($product->image_url)->toBeString()->not->toContain('uploads/products');
    } finally {
        File::delete($legacyFiles);
        foreach (['business', 'products', 'users'] as $dir) {
            @rmdir(public_path("uploads/{$dir}"));
        }
    }
});
