<?php

namespace Tests\Feature;

use Tests\TestCase;

class PosPwaAssetsTest extends TestCase
{
    public function test_pos_web_app_manifest_is_configured_for_standalone_landscape_installation(): void
    {
        $manifestPath = public_path('manifest.webmanifest');

        $this->assertFileExists($manifestPath);

        $manifest = json_decode(file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('/admin/pos-sales', $manifest['start_url']);
        $this->assertSame('/admin/', $manifest['scope']);
        $this->assertSame('standalone', $manifest['display']);
        $this->assertSame('landscape', $manifest['orientation']);
        $this->assertCount(3, $manifest['icons']);

        foreach (['public/images/brand/pwa-icon-192.svg', 'public/images/brand/pwa-icon-512.svg'] as $icon) {
            $this->assertFileExists(base_path($icon));
        }
    }

    public function test_pos_service_worker_only_caches_public_shell_and_versioned_build_assets(): void
    {
        $serviceWorkerPath = public_path('sw.js');

        $this->assertFileExists($serviceWorkerPath);

        $serviceWorker = file_get_contents($serviceWorkerPath);

        $this->assertStringContainsString("url.pathname.startsWith('/build/assets/')", $serviceWorker);
        $this->assertStringContainsString('PRECACHE_URLS', $serviceWorker);
        $this->assertStringContainsString("request.method !== 'GET'", $serviceWorker);
        $this->assertStringNotContainsString("url.pathname.startsWith('/admin')", $serviceWorker);
        $this->assertStringNotContainsString("request.mode === 'navigate'", $serviceWorker);
    }
}
