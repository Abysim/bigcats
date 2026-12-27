<?php

namespace Tests\Feature\Api;

use App\Models\News;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class NewsApiTest extends TestCase
{
    use RefreshDatabase, ApiTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAuth();
        $this->setUpFakeImageDownload();
    }

    private function validNewsPayload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Test News Title',
            'date' => '2025-07-01',
            'content' => 'Test content',
            'image' => 'https://example.com/image.jpg',
            'image_caption' => 'A caption',
            'is_original' => true,
            'tags' => ['TestTag'],
        ], $overrides);
    }


    public function test_create_news_requires_authentication(): void
    {
        $response = $this->postJson('/api/news/create', []);

        $response->assertStatus(401);
    }

    public function test_create_news_validates_required_fields(): void
    {
        $response = $this->withToken($this->token)->postJson('/api/news/create', []);

        $response->assertStatus(400)
            ->assertJsonStructure(['status', 'errors'])
            ->assertJson(['status' => 'error']);
    }

    public function test_create_news_validates_field_types(): void
    {
        $response = $this->withToken($this->token)->postJson('/api/news/create', [
            'title' => '',
            'content' => '',
            'date' => 'not-a-date',
            'image' => 'not-a-url',
            'image_caption' => '',
            'is_original' => 'not-bool',
            'tags' => 'not-array',
        ]);

        $response->assertStatus(400)
            ->assertJson(['status' => 'error']);
    }

    public function test_create_news_rejects_duplicate_title_and_date(): void
    {
        News::withoutEvents(fn () => News::factory()->create([
            'title' => 'Tiger Spotted',
            'date' => '2025-06-15',
        ]));

        $response = $this->withToken($this->token)->postJson('/api/news/create',
            $this->validNewsPayload(['title' => 'Tiger Spotted', 'date' => '2025-06-15']),
        );

        $response->assertStatus(400)
            ->assertJson([
                'status' => 'error',
                'errors' => ['News with this title and date already exists'],
            ]);
    }

    public function test_a_browser_without_a_token_gets_401_too(): void
    {
        Exceptions::fake();

        foreach (['news', 'articles', 'photos'] as $type) {
            $this->post("/api/$type/create", [], ['Accept' => 'text/html'])->assertStatus(401)->assertJson(['message' => 'Unauthenticated.']);
        }

        Exceptions::assertNothingReported();
    }

    public function test_texts_longer_than_their_columns_are_refused_before_the_image_is_saved(): void
    {
        foreach (['title' => 255, 'image_caption' => 1024, 'source_name' => 255, 'author' => 255] as $field => $length) {
            $this->withToken($this->token)->postJson('/api/news/create', $this->validNewsPayload([$field => str_repeat('я', $length + 1)]))
                ->assertStatus(400)
                ->assertJson(['status' => 'error']);
        }

        $this->assertDatabaseCount('news', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_a_content_that_its_column_cannot_hold_is_refused_before_the_image_is_saved(): void
    {
        // As HTML: <p>…</p> and a line break around the text.
        $fits = str_repeat('я', 32763) . 'a';
        $this->assertSame(65535, strlen("<p>$fits</p>\n"));

        $this->withToken($this->token)->postJson('/api/news/create', $this->validNewsPayload(['content' => $fits . 'a']))
            ->assertStatus(400)
            ->assertJson(['status' => 'error']);
        $this->assertDatabaseCount('news', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());

        $this->withToken($this->token)->postJson('/api/news/create', $this->validNewsPayload(['content' => $fits]))->assertOk();
        $this->assertSame("<p>$fits</p>\n", News::sole()->content);
    }

    public function test_every_title_gets_an_address(): void
    {
        foreach (['!!!', '???', str_repeat('щ', 255)] as $title) {
            $this->withToken($this->token)->postJson('/api/news/create', $this->validNewsPayload(['title' => $title]))->assertOk();
            $news = News::firstWhere('title', $title);
            $this->assertNotSame('', $news->slug);
            $this->get($news->getUrl())->assertOk();
        }

        $this->get('/news')->assertOk();
        $this->artisan('sitemap:generate')->assertSuccessful();
    }

    public function test_a_fault_in_the_sitemap_does_not_stop_the_news(): void
    {
        Exceptions::fake();
        $tag = $this->createTag('Amur Tiger');
        Artisan::shouldReceive('call')->once()->andThrow(new RuntimeException('sitemap'));

        $this->withToken($this->token)->postJson('/api/news/create', $this->validNewsPayload(['tags' => [$tag->fresh()->short_name]]))->assertOk();

        $this->assertSame([$tag->id], News::firstWhere('title', 'Test News Title')->tags->modelKeys());
        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'sitemap');
    }

    public function test_create_news_successfully(): void
    {
        $this->createTag('Amur Tiger');

        $response = $this->withToken($this->token)->postJson('/api/news/create',
            $this->validNewsPayload([
                'title' => 'New Tiger Found',
                'source_url' => 'https://example.com/source',
                'source_name' => 'Example News',
                'author' => 'John Doe',
                'tags' => ['AmurTiger'],
            ]),
        );

        $response->assertStatus(200)
            ->assertJson(['status' => 'success'])
            ->assertJsonStructure(['status', 'image', 'url']);

        $this->assertDatabaseHas('news', [
            'title' => 'New Tiger Found',
            'slug' => 'new-tiger-found',
            'is_published' => true,
            'is_original' => true,
        ]);
    }

    public function test_create_news_converts_markdown_to_html(): void
    {
        $this->createTag('Lions');

        $this->withToken($this->token)->postJson('/api/news/create',
            $this->validNewsPayload([
                'title' => 'Markdown Test',
                'content' => '**Bold** text and _italic_ text',
                'tags' => ['Lions'],
            ]),
        );

        $news = News::where('title', 'Markdown Test')->first();
        $this->assertNotNull($news);
        $this->assertStringContainsString('<strong>Bold</strong>', $news->content);
        $this->assertStringContainsString('<em>italic</em>', $news->content);
    }

    public function test_create_news_syncs_tags(): void
    {
        $tag1 = $this->createTag('Bengal Tiger');
        $tag2 = $this->createTag('India');

        $this->withToken($this->token)->postJson('/api/news/create',
            $this->validNewsPayload([
                'title' => 'Tag Sync Test',
                'tags' => ['BengalTiger', 'India'],
            ]),
        );

        $news = News::where('title', 'Tag Sync Test')->first();
        $this->assertNotNull($news);
        $this->assertCount(2, $news->tags);
        $this->assertTrue($news->tags->contains($tag1));
        $this->assertTrue($news->tags->contains($tag2));
    }

    public function test_create_news_saves_image(): void
    {
        $this->createTag('Leopard');

        $this->withToken($this->token)->postJson('/api/news/create',
            $this->validNewsPayload([
                'title' => 'Image Test',
                'image' => 'https://example.com/photo.jpg',
                'tags' => ['Leopard'],
            ]),
        );

        $news = News::where('title', 'Image Test')->first();
        $this->assertNotNull($news);
        $this->assertNotEmpty($news->image);
        $this->assertStringStartsWith('news/', $news->image);
        Storage::disk('public')->assertExists($news->image);
    }
}
