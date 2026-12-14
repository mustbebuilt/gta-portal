<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/** Hotfix after Patch 08.1 Wave 2: the login deep link only keeps same-site destinations. */
class Patch081HotfixLoginRedirectTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_login_intended_keeps_same_site_paths_and_ignores_external_or_malformed_destinations(): void
    {
        $this->get('/login?intended=/apprentices/61/journey')->assertOk();
        $this->assertSame('/apprentices/61/journey', session('url.intended'));

        foreach (['https://evil.example/phish', '//evil.example/phish', '/\\evil.example', 'javascript:alert(1)'] as $bad) {
            $this->flushSession();
            $this->get('/login?intended='.urlencode($bad))->assertOk();
            $this->assertNull(session('url.intended'), 'Unsafe destination kept: '.$bad);
        }

        $this->flushSession();
        $own = url('/reviews');
        $this->get('/login?intended='.urlencode($own))->assertOk();
        $this->assertSame($own, session('url.intended'));
    }
}
