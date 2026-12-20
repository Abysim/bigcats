<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\News;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The main pages render after a framework upgrade: the public site, the admin panel and the sitemap.
 */
class SmokeTest extends TestCase
{
    use RefreshDatabase;

    private Article $root;

    private Article $child;

    private News $news;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = Article::factory()->create(['parent_id' => null, 'slug' => 'home', 'title' => 'Smoke Root Title', 'is_published' => true]);
        $this->child = Article::factory()->create(['parent_id' => $this->root->id, 'slug' => 'lion', 'title' => 'Smoke Lion Article', 'is_published' => true]);
        $this->news = News::withoutEvents(fn () => News::factory()->create([
            'title' => 'Smoke News Title',
            'source_url' => 'https://example.com/a',
            'date' => now()->toDateString(),
            'is_published' => true,
            'is_original' => true,
        ]))->fresh(); // year, month and day are generated columns
    }

    public function test_public_pages_render(): void
    {
        $this->get('/')->assertOk();
        $this->get('/news')->assertOk()->assertSee('Smoke News Title');
        $this->get($this->news->getUrl())->assertOk()->assertSee('Smoke News Title');
        $this->get($this->child->getUrl())->assertOk()->assertSee('Smoke Lion Article');
    }

    public function test_admin_panel_renders(): void
    {
        $this->get('/admin')->assertRedirect();
        $this->get('/admin/login')->assertOk();

        $admin = User::factory()->create(['id' => 1]);
        $this->actingAs($admin);
        $this->get('/admin')->assertOk();
        $this->get('/admin/news')->assertOk()->assertSee('Smoke News Title');
        $this->get('/admin/articles')->assertOk()->assertSee('Smoke Lion Article');
    }

    public function test_sitemap_generates(): void
    {
        $dir = storage_path('framework/testing/smoke-public');
        File::ensureDirectoryExists($dir);
        $this->app->usePublicPath($dir);

        try {
            $this->artisan('sitemap:generate')->assertSuccessful();
            $xml = (string) file_get_contents("$dir/sitemap.xml");
            $this->assertStringContainsString($this->news->getUrl(), $xml);
            $this->assertStringContainsString($this->child->getUrl(), $xml);
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
