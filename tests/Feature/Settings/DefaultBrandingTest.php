<?php

use App\Models\BusinessSetting;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\File;

const BRANDING_BLOB_HOST = 'https://abc123.public.blob.vercel-storage.com';

it('ships every default brand file referenced by the app', function (string $file) {
    expect(public_path($file))->toBeFile();
})->with([
    'stokity-icon.png',
    'favicon.ico',
    'favicon.svg',
    'apple-touch-icon.png',
]);

it('falls back to the platform icon when a tenant has no logo', function () {
    $settings = new BusinessSetting(['name' => 'Sin logo']);

    expect($settings->logo_url)->toBe(asset('stokity-icon.png'));
});

it('keeps the tenant logo untouched', function () {
    $url = BRANDING_BLOB_HOST.'/stokity/t1/settings/logo.webp';
    $settings = new BusinessSetting(['name' => 'Con logo', 'logo' => $url]);

    expect($settings->logo_url)->toBe($url);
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
