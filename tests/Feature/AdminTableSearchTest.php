<?php

namespace Tests\Feature;

use App\Filament\Resources\NewsResource\Pages\ListNews;
use App\Models\News;
use App\Models\Tag;
use App\Models\TagType;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The search field above the tables of the admin panel. */
class AdminTableSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create(['id' => 1]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_every_table_can_be_searched(): void
    {
        $pages = array_map(
            fn (string $resource): string => $resource::getPages()['index']->getPage(),
            array_values(Filament::getPanel('admin')->getResources()),
        );
        $this->assertContains(ListNews::class, $pages);

        foreach ($pages as $page) {
            $this->assertTrue(is_subclass_of($page, ListRecords::class), $page);
            Livewire::test($page)->searchTable('лев')->assertOk()->assertCountTableRecords(0);
        }
    }

    #[DataProvider('searches')]
    public function test_news_are_found_by_title_source_and_tag(string $search, array $titles): void
    {
        $type = TagType::factory()->create();
        $tags = collect(['лев', 'тигр'])->map(fn (string $name, int $i): Tag => Tag::factory()->create([
            'type_id' => $type->id, 'slug' => "tag-$i", 'name' => $name, 'parent_id' => null,
        ]));
        $news = fn (string $title, string $source, array $tags): News => News::withoutEvents(function () use ($title, $source, $tags): News {
            $news = News::factory()->create(['title' => $title, 'source_name' => $source, 'source_url' => 'https://example.com/a']);
            $news->tags()->attach($tags);

            return $news;
        });
        $all = collect([
            $news('Прайд біля річки', 'Перше джерело', [$tags[0]->id]),
            $news('Два хижаки', 'Друге джерело', $tags->pluck('id')->all()),
            $news('Заповідник', 'Перше джерело', []),
        ]);

        [$found, $others] = $all->partition(fn (News $news): bool => in_array($news->title, $titles, true));
        Livewire::test(ListNews::class)
            ->searchTable($search)
            ->assertCanSeeTableRecords($found)
            ->assertCanNotSeeTableRecords($others)
            ->assertCountTableRecords(count($titles));
    }

    public static function searches(): array
    {
        return [
            'title' => ['Прайд', ['Прайд біля річки']],
            'source' => ['Перше', ['Прайд біля річки', 'Заповідник']],
            'tag' => ['лев', ['Прайд біля річки', 'Два хижаки']],
            'second tag' => ['тигр', ['Два хижаки']],
            'both tags' => ['лев тигр', ['Два хижаки']],
            'tag and source' => ['лев Перше', ['Прайд біля річки']],
            'nothing' => ['рись', []],
        ];
    }

    public function test_the_tags_of_news_are_shown(): void
    {
        $type = TagType::factory()->create();
        $news = News::withoutEvents(fn (): News => News::factory()->create(['source_url' => 'https://example.com/a']));
        foreach (['лев', 'тигр'] as $i => $name) {
            $news->tags()->attach(Tag::factory()->create(['type_id' => $type->id, 'slug' => "tag-$i", 'name' => $name, 'parent_id' => null]));
        }

        $html = Livewire::test(ListNews::class)->html();

        $this->assertMatchesRegularExpression('/лев\s*,\s*тигр/u', preg_replace('/\s+/', ' ', strip_tags($html)));
        $this->assertStringContainsString('Tags', $html);
    }
}
