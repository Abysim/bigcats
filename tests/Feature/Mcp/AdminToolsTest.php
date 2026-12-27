<?php

namespace Tests\Feature\Mcp;

use App\Filament\Resources\NewsResource\Pages\CreateNews;
use App\Mcp\Servers\SiteServer;
use App\Mcp\Tools\AdminDeleteTool;
use App\Mcp\Tools\AdminGetTool;
use App\Mcp\Tools\AdminListTool;
use App\Mcp\Tools\AdminSaveTool;
use App\Models\Article;
use App\Models\News;
use App\Models\Photo;
use App\Models\Tag;
use App\Models\TagType;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class AdminToolsTest extends TestCase
{
    use RefreshDatabase;

    private TagType $type;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->type = TagType::create(['name' => 'Вид']);
    }

    private function news(array $attrs = []): News
    {
        return News::withoutEvents(fn () => News::create($attrs + [
            'date' => '2026-12-01', 'slug' => 'lev', 'title' => 'Лев', 'content' => '<p>x</p>',
            'is_original' => true, 'is_published' => true,
        ]));
    }

    public function test_list_in_the_tables_order_with_search_and_pages(): void
    {
        $lion = Tag::create(['slug' => 'lion', 'name' => 'Лев', 'type_id' => $this->type->id]);
        $this->news(['date' => '2026-12-01', 'slug' => 'a', 'title' => 'Старша'])->tags()->attach($lion);
        $this->news(['date' => '2026-12-05', 'slug' => 'b', 'title' => 'Новіша']);

        SiteServer::tool(AdminListTool::class, ['type' => 'news'])->assertSee('"total":2')->assertSee('"title":"Новіша"');
        SiteServer::tool(AdminListTool::class, ['type' => 'news', 'search' => 'Лев'])->assertSee('"total":1')->assertSee('Старша');
        SiteServer::tool(AdminListTool::class, ['type' => 'news', 'per_page' => 1, 'page' => 2])->assertSee('Старша')->assertDontSee('Новіша');
        SiteServer::tool(AdminListTool::class, ['type' => 'user'])->assertHasErrors();
        SiteServer::tool(AdminListTool::class, ['type' => 'news', 'search' => '100%'])->assertSee('"total":0');
    }

    public function test_get_shows_the_form_fields_and_tags(): void
    {
        $tag = Tag::create(['slug' => 'lion', 'name' => 'Лев', 'type_id' => $this->type->id]);
        $news = $this->news();
        $news->tags()->attach($tag);

        SiteServer::tool(AdminGetTool::class, ['type' => 'news', 'id' => $news->id])
            ->assertSee('"date":"2026-12-01"')->assertSee('"slug":"lev"')->assertSee('"tags":[{"id":' . $tag->id . ',"name":"Лев"}]')
            ->assertSee('"url":');
        SiteServer::tool(AdminGetTool::class, ['type' => 'news', 'id' => 999])->assertHasErrors(['no news 999']);
    }

    public function test_create_fills_the_slug_and_defaults_and_rebuilds_the_sitemap(): void
    {
        $tag = Tag::create(['slug' => 'tiger', 'name' => 'Тигр', 'type_id' => $this->type->id]);

        SiteServer::tool(AdminSaveTool::class, ['type' => 'news', 'fields' => [
            'date' => '2026-12-19', 'title' => 'Тигри повернулися', 'content' => '<p>Текст</p>', 'tags' => [$tag->id],
        ]])->assertHasNoErrors()->assertSee('"changed":[');

        $news = News::where('title', 'Тигри повернулися')->firstOrFail();
        $this->assertSame(\Illuminate\Support\Str::slug('Тигри повернулися', language: config('app.locale')), $news->slug);
        $this->assertNotSame('', $news->slug);
        $this->assertTrue($news->is_published);
        $this->assertFalse($news->is_original);
        $this->assertSame([$tag->id], $news->tags->pluck('id')->all());
        $this->assertFileExists(public_path('sitemap.xml'));
    }

    public function test_a_title_that_gives_no_slug_asks_for_one(): void
    {
        $fields = ['date' => '2026-12-19', 'title' => '!!!', 'content' => '<p>Текст</p>'];

        SiteServer::tool(AdminSaveTool::class, ['type' => 'news', 'fields' => $fields])->assertHasErrors();
        $this->assertDatabaseCount('news', 0);
        SiteServer::tool(AdminSaveTool::class, ['type' => 'news', 'fields' => $fields + ['slug' => 'novyna']])->assertHasNoErrors();

        // The admin panel's form does the same.
        $this->actingAs(User::factory()->create(['id' => 1]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(CreateNews::class)
            ->fillForm(['date' => '2026-12-20', 'title' => '???', 'content' => '<p>Текст</p>'])
            ->call('create')
            ->assertHasFormErrors(['slug' => 'required']);
    }

    public function test_edit_changes_only_the_given_fields_like_the_toggles(): void
    {
        $news = $this->news();

        SiteServer::tool(AdminSaveTool::class, ['type' => 'news', 'id' => $news->id, 'fields' => ['is_published' => false]])
            ->assertSee('"changed":["is_published"]');
        $news->refresh();
        $this->assertFalse($news->is_published);
        $this->assertSame('Лев', $news->title);

        SiteServer::tool(AdminSaveTool::class, ['type' => 'news', 'id' => $news->id, 'fields' => ['title' => '']])->assertHasErrors();
        SiteServer::tool(AdminSaveTool::class, ['type' => 'news', 'id' => $news->id, 'fields' => ['author' => 'x']])
            ->assertHasErrors(['not a field of the news form: author']);
        SiteServer::tool(AdminSaveTool::class, ['type' => 'news', 'id' => $news->id, 'fields' => ['image' => 'news/missing.jpg']])->assertHasErrors();
        Storage::disk('public')->put('news/lion.jpg', 'x');
        SiteServer::tool(AdminSaveTool::class, ['type' => 'news', 'id' => $news->id, 'fields' => ['image' => 'news/lion.jpg']])->assertHasNoErrors();
        SiteServer::tool(AdminSaveTool::class, ['type' => 'news', 'id' => $news->id, 'fields' => ['image_caption' => 'token=<secret>']])->assertHasErrors();
        SiteServer::tool(AdminSaveTool::class, ['type' => 'news', 'id' => 999, 'fields' => ['title' => 'x']])->assertHasErrors(['no news 999']);
    }

    public function test_unique_pairs_and_parents_are_checked(): void
    {
        $this->news(['date' => '2026-12-01', 'slug' => 'lev']);
        $other = $this->news(['date' => '2026-12-01', 'slug' => 'tyhr']);
        SiteServer::tool(AdminSaveTool::class, ['type' => 'news', 'id' => $other->id, 'fields' => ['slug' => 'lev']])->assertHasErrors();

        $root = Article::create(['slug' => 'koty', 'title' => 'Коти', 'priority' => 0, 'is_published' => true]);
        $child = Article::create(['slug' => 'lev', 'title' => 'Лев', 'priority' => 0, 'is_published' => true, 'parent_id' => $root->id]);
        SiteServer::tool(AdminSaveTool::class, ['type' => 'article', 'id' => $root->id, 'fields' => ['parent_id' => $child->id]])->assertHasErrors();
        SiteServer::tool(AdminSaveTool::class, ['type' => 'article', 'fields' => ['title' => 'Лев', 'parent_id' => $root->id]])->assertHasErrors();
        SiteServer::tool(AdminSaveTool::class, ['type' => 'article', 'fields' => ['title' => 'Лев']])->assertHasNoErrors();
        $this->assertSame(2, Article::where('slug', 'lev')->count());

        SiteServer::tool(AdminSaveTool::class, ['type' => 'tag', 'fields' => ['slug' => 'x', 'name' => 'Ягуар']])->assertHasErrors();
        SiteServer::tool(AdminSaveTool::class, ['type' => 'tag', 'fields' => ['slug' => 'jaguar', 'name' => 'Ягуар', 'type_id' => $this->type->id]])->assertHasNoErrors();
        SiteServer::tool(AdminSaveTool::class, ['type' => 'tag', 'fields' => ['slug' => 'j2', 'name' => 'Ягуар', 'type_id' => $this->type->id]])->assertHasErrors();

        SiteServer::tool(AdminSaveTool::class, ['type' => 'photo', 'fields' => ['name' => 'Лев', 'author_name' => 'A',
            'flickr_link' => 'not a url', 'thumbnail_url' => 'https://live.staticflickr.com/1.jpg', 'thumbnail_width' => 500, 'thumbnail_height' => 300]])->assertHasErrors();
        SiteServer::tool(AdminSaveTool::class, ['type' => 'photo', 'fields' => ['name' => 'Лев', 'author_name' => 'A',
            'flickr_link' => 'https://www.flickr.com/photos/a/1', 'thumbnail_url' => 'https://live.staticflickr.com/1.jpg', 'thumbnail_width' => 500, 'thumbnail_height' => 300]])->assertHasNoErrors();
        $this->assertTrue(Photo::firstOrFail()->is_published);
    }

    public function test_source_url_must_be_a_web_address_and_content_is_sanitized(): void
    {
        $news = $this->news();
        foreach (['javascript:alert(1)', 'data:text/html;base64,PHNjcmlwdD4=', '" onmouseover="alert(1)'] as $bad) {
            SiteServer::tool(AdminSaveTool::class, ['type' => 'news', 'id' => $news->id, 'fields' => ['source_url' => $bad]])->assertHasErrors();
        }
        SiteServer::tool(AdminSaveTool::class, ['type' => 'news', 'id' => $news->id, 'fields' => ['source_url' => 'https://example.com/a?b=1']])->assertHasNoErrors();
        SiteServer::tool(AdminSaveTool::class, ['type' => 'photo', 'fields' => ['name' => 'Лев', 'author_name' => 'A',
            'flickr_link' => 'javascript:alert(1)', 'thumbnail_url' => 'https://live.staticflickr.com/1.jpg', 'thumbnail_width' => 1, 'thumbnail_height' => 1]])->assertHasErrors();

        SiteServer::tool(AdminSaveTool::class, ['type' => 'news', 'id' => $news->id, 'fields' => [
            'content' => '<p onclick="alert(1)">Лев<script>alert(2)</script><img src="x" onerror="alert(3)"></p>',
        ]])->assertHasNoErrors();
        $content = $news->refresh()->content;
        $this->assertStringContainsString('Лев', $content);
        $this->assertStringNotContainsString('<script', $content);
        $this->assertStringNotContainsString('onclick', $content);
        $this->assertStringNotContainsString('onerror', $content);
    }

    public function test_the_source_link_and_tag_names_are_escaped_where_they_are_shown(): void
    {
        $tag = Tag::create(['slug' => 'lion', 'name' => '<img src=x onerror=alert(1)>', 'type_id' => $this->type->id]);
        $news = $this->news(['source_name' => '<b onmouseover=alert(1)>Src</b>', 'source_url' => 'https://example.com/?a="><script>alert(1)</script>']);
        $news->tags()->attach($tag);

        $link = (string) \App\Helpers\SourceLink::format($news->source_name, $news->source_url);
        $this->assertStringNotContainsString('<script', $link);
        $this->assertStringNotContainsString('<b ', $link);
        $this->assertStringContainsString('&lt;b onmouseover=alert(1)&gt;Src&lt;/b&gt;', $link);
        $this->assertSame(e('<b>x</b>'), (string) \App\Helpers\SourceLink::format('<b>x</b>', null));

        $page = $this->get($news->refresh()->getUrl());
        $page->assertOk();
        $page->assertDontSee('<img src=x onerror=alert(1)>', false);
        $page->assertSee(e('<img src=x onerror=alert(1)>'), false);
        $page->assertDontSee('<b onmouseover=alert(1)>', false);
        $page->assertDontSee('"><script>alert(1)</script>', false);
    }

    public function test_delete_removes_the_records_and_names_missing_ids(): void
    {
        $a = $this->news(['slug' => 'a']);
        $b = $this->news(['slug' => 'b']);

        SiteServer::tool(AdminDeleteTool::class, ['type' => 'news', 'ids' => [$a->id, 999]])
            ->assertSee('"missing":[999]')->assertSee('"id":' . $a->id);
        $this->assertNull(News::find($a->id));
        $this->assertNotNull(News::find($b->id));
        SiteServer::tool(AdminDeleteTool::class, ['type' => 'news', 'ids' => []])->assertHasErrors();
    }
}
