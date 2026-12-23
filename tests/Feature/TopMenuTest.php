<?php

namespace Tests\Feature;

use App\Models\Article;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The "Головна" menu in the top bar: the frontpage's featured articles.
 */
class TopMenuTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_menu_links_the_featured_articles_and_the_links_open(): void
    {
        $root = Article::factory()->create(['slug' => 'home', 'parent_id' => null, 'is_published' => true]);
        foreach (['lion' => 'Лев', 'tiger' => 'Тигр'] as $slug => $title) {
            Article::factory()->create(['slug' => $slug, 'title' => $title, 'parent_id' => $root->id, 'is_published' => true, 'is_featured' => true]);
        }

        $html = $this->get('/news')->assertOk()->getContent();

        // The styles in theme.css open the panel when the pointer or the focus is on the item around it.
        $this->assertSame(1, preg_match('#<li\s+class="fi-topbar-dropdown [^"]*"([^>]*)>(.*?)</li>#s', $html, $menu));
        // A click's focus must not outlive the pointer: the next key press would open the panel and leave it open.
        $this->assertStringContainsString('x-on:mousedown="pressed = ', $menu[1]);
        $this->assertStringContainsString('x-on:mouseleave="pressed?.blur()', $menu[1]);
        $this->assertStringContainsString('Головна', $menu[2]);
        [, $panel] = explode('fi-topbar-dropdown-panel', $menu[2]);
        preg_match_all('#<a href="([^"]+)"[^>]*>\s*(.*?)\s*</a>#su', $panel, $links);
        $this->assertEqualsCanonicalizing(['/lion' => 'Лев', '/tiger' => 'Тигр'], array_combine($links[1], $links[2]));
        foreach ($links[1] as $url) {
            $this->get($url)->assertOk();
        }
    }
}
