<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TopbarSearchAndDashboardLayoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_layout_and_error_views_reference_cache_busted_blueprint_css_versions(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->get(route('home.index'))
            ->assertOk()
            ->assertSee('gta-blueprint.css?v=5', false)
            ->assertSee('gta-blueprint-components.css?v=3', false);

        foreach (['errors.403', 'errors.409', 'errors.419'] as $errorView) {
            $template = (string) file_get_contents(resource_path('views/'.str_replace('.', '/', $errorView).'.blade.php'));
            $this->assertMatchesRegularExpression('/gta-blueprint\.css[\'"]\)\s*\}\}\?v=5/', $template);
            $this->assertMatchesRegularExpression('/gta-blueprint-components\.css[\'"]\)\s*\}\}\?v=3/', $template);
        }
    }

    public function test_blueprint_stylesheets_prevent_vertical_search_inflation_and_preserve_responsive_proportions(): void
    {
        $blueprintCss = (string) file_get_contents(public_path('assets/gta-blueprint.css'));
        $componentsCss = (string) file_get_contents(public_path('assets/gta-blueprint-components.css'));

        $this->assertStringContainsString(
            '.gta-blueprint main { width: 100%; max-width: 1680px; margin: 0; padding: 28px; }',
            $blueprintCss
        );
        $this->assertStringContainsString('white-space: nowrap', $blueprintCss);

        $this->assertStringContainsString('.gta-blueprint .topbar-search-wrap', $componentsCss);
        $this->assertStringContainsString('flex: 1 1 260px;', $componentsCss);
        $this->assertStringContainsString('max-inline-size: 420px;', $componentsCss);
        $this->assertStringContainsString('min-inline-size: 0;', $componentsCss);

        $this->assertStringContainsString('.gta-blueprint .topbar-search-wrap > .theme117-search', $componentsCss);
        $this->assertStringContainsString('flex: 0 0 auto;', $componentsCss);
        $this->assertStringContainsString('inline-size: 100%;', $componentsCss);

        $this->assertStringContainsString('flex-wrap: nowrap;', $componentsCss);
        $this->assertStringContainsString('padding: 2px 4px;', $componentsCss);
        $this->assertStringContainsString('@media (max-width: 1000px)', $componentsCss);
        $this->assertStringContainsString('@media (max-width: 850px)', $componentsCss);
        $this->assertStringContainsString('@media (max-width: 640px)', $componentsCss);
    }

    public function test_topbar_renders_search_wrap_only_for_authorised_roles_while_preserving_account_toolbar(): void
    {
        foreach (['admin', 'ceo', 'tutor', 'apprentice'] as $role) {
            $user = User::factory()->create(['role' => $role]);

            $this->actingAs($user)
                ->get(route('home.index'))
                ->assertOk()
                ->assertSee('class="topbar-search-wrap"', false)
                ->assertSee('id="theme117-search"', false)
                ->assertSee('class="theme117-account"', false)
                ->assertSee('class="toolbar"', false);
        }

        foreach (['employer', 'mentor'] as $role) {
            $user = User::factory()->create(['role' => $role]);

            $this->actingAs($user)
                ->get(route('home.index'))
                ->assertOk()
                ->assertDontSee('class="topbar-search-wrap"', false)
                ->assertDontSee('id="theme117-search"', false)
                ->assertSee('class="theme117-account"', false)
                ->assertSee('class="toolbar"', false);
        }
    }
}
