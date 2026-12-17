<?php

namespace Tests\Feature;

use Tests\TestCase;

class PwaTest extends TestCase
{
    public function test_manifest_is_public_and_installable(): void
    {
        $res = $this->get(route('pwa.manifest', absolute: false))->assertOk();

        $this->assertStringContainsString('manifest+json', $res->headers->get('Content-Type'));

        $m = $res->json();
        $this->assertSame('standalone', $m['display']);
        $this->assertNotEmpty($m['name']);
        $this->assertStringEndsWith('/dashboard', $m['start_url']);

        $sizes = collect($m['icons'])->pluck('sizes')->all();
        $this->assertContains('192x192', $sizes);
        $this->assertContains('512x512', $sizes);
        $this->assertNotEmpty($m['shortcuts']);
    }

    public function test_every_file_the_manifest_names_exists(): void
    {
        $m = $this->get(route('pwa.manifest', absolute: false))->json();

        foreach ($m['icons'] as $icon) {
            $this->assertFileExists(public_path(ltrim(parse_url($icon['src'], PHP_URL_PATH), '/')));
        }
        foreach (['sw.js', 'offline.html', 'icons/apple-touch-icon.png', 'icons/favicon-32.png'] as $file) {
            $this->assertFileExists(public_path($file));
        }
    }

    public function test_pages_link_the_manifest_and_icons(): void
    {
        $this->get('/login')->assertOk()
            ->assertSee('rel="manifest"', false)
            ->assertSee('apple-touch-icon', false)
            ->assertSee('name="theme-color"', false);
    }

    public function test_service_worker_never_stores_pages_or_data(): void
    {
        $sw = file_get_contents(public_path('sw.js'));

        $this->assertStringContainsString("request.method !== 'GET'", $sw);   // posts and edits always go live
        $this->assertStringContainsString('/build/assets/', $sw);              // only the app's own files are kept
        $this->assertStringNotContainsString('cache.put(event.request', $sw);
        $this->assertStringContainsString('/offline.html', file_get_contents(public_path('sw.js')));
        $this->assertStringContainsString('Retry', file_get_contents(public_path('offline.html')));
    }
}
