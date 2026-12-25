<?php

namespace Tests\Feature;

use App\Filament\App\Resources\NewsResource\Pages\ListNews;
use App\Filament\App\Resources\NewsResource\Widgets\LatestNews;
use App\Filament\App\Resources\PhotoResource\Pages\ListPhotos;
use App\Filament\App\Resources\PhotoResource\Widgets\SpeciesPhotos;
use App\Filament\App\Resources\TagResource\Pages\ListTags;
use App\Filament\App\Resources\TagResource\Widgets\TagCloud;
use App\Models\News;
use App\Models\Photo;
use App\Models\Tag;
use App\Models\TagType;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionProperty;
use Tests\TestCase;

/** The site sets the properties of its pages and widgets; the browser only pages, sorts and searches. */
class WidgetPropertiesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('app'));
        $tag = Tag::factory()->create([
            'type_id' => TagType::factory()->create()->id, 'slug' => 'lion', 'name' => 'лев', 'parent_id' => null,
        ]);
        foreach (range(1, 12) as $day) {
            News::withoutEvents(fn () => News::factory()->create([
                'title' => sprintf('Новина №%02d', $day),
                'slug' => "news-$day",
                'date' => sprintf('2026-12-%02d', $day),
                'source_url' => 'https://example.com/a',
                'content' => '<p>Текст</p>',
                'is_published' => true,
                'is_original' => true,
            ]))->tags()->attach($tag);
        }
    }

    public function test_all_properties_of_the_public_pages_and_widgets_are_locked(): void
    {
        $components = 0;
        foreach (File::allFiles(app_path('Filament/App')) as $file) {
            $class = new ReflectionClass('App\\Filament\\App\\' . str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname()));
            if (!$class->isSubclassOf(Component::class)) {
                continue;
            }
            $components++;
            foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
                // A trait's property counts as the class's own.
                if ($property->isStatic() || !str_starts_with($property->getDeclaringClass()->getName(), 'App\\')) {
                    continue;
                }
                $this->assertNotEmpty($property->getAttributes(Locked::class), "{$class->getName()}::\${$property->getName()} needs #[Locked]");
            }
        }
        $this->assertGreaterThanOrEqual(10, $components);
    }

    #[DataProvider('properties')]
    public function test_a_property_does_not_change_from_the_browser(string $component, array $parameters, string $property, mixed $value): void
    {
        $test = Livewire::test($component, $parameters);
        $before = $test->get($property);

        try {
            $test->set($property, $value);
            $this->fail("$property has changed");
        } catch (CannotUpdateLockedPropertyException) {
            $this->assertSame($before, $test->get($property));
        }
    }

    public static function properties(): array
    {
        return [
            [TagCloud::class, [], 'relation', 'photos'],
            [TagCloud::class, [], 'heading', 'x'],
            [TagCloud::class, [], 'maxSize', 5],
            [LatestNews::class, [], 'count', 500],
            [LatestNews::class, [], 'header', 'x'],
            [LatestNews::class, [], 'grid.default', 'x'],
            [ListNews::class, [], 'yearSlug', '2025'],
            [ListTags::class, [], 'tagSlug', 'tiger'],
            [ListPhotos::class, [], 'cursorId', 1],
            [SpeciesPhotos::class, ['photoIds' => [1]], 'photoIds', [1, 2]],
        ];
    }

    public function test_the_lists_still_page(): void
    {
        foreach ([ListNews::class, ListTags::class] as $page) {
            Livewire::test($page)
                ->assertSee('Новина №12')->assertDontSee('Новина №01')
                ->call('gotoPage', 2)
                ->assertSee('Новина №01')->assertDontSee('Новина №12')
                ->set('tableRecordsPerPage', 25)
                ->assertSee('Новина №12');
        }
    }

    public function test_a_list_shows_only_so_many_records_at_once(): void
    {
        $this->moreNews(48); // 60 in all

        foreach ([ListNews::class, ListTags::class] as $page) {
            $test = Livewire::test($page)->assertSet('tableRecordsPerPage', 10)->assertDontSeeHtml('value="all"');
            foreach ([5 => 5, '25' => 25, 50 => 50] as $number => $shown) {
                $test->set('tableRecordsPerPage', (string) $number)->assertCountTableRecords(60);
                $this->assertCount($shown, $test->instance()->getTableRecords());
            }
            foreach (['all', 60, 100, 100000, 51, 0, -1, '50.5', '25abc', true, null, [50], ['all']] as $number) {
                $test->set('tableRecordsPerPage', $number)->assertSet('tableRecordsPerPage', 10);
                $this->assertCount(10, $test->instance()->getTableRecords());
            }
        }
    }

    public function test_a_list_remembers_the_number_but_not_all(): void
    {
        $this->moreNews(48);

        foreach ([ListNews::class, ListTags::class] as $page) {
            Livewire::test($page)->set('tableRecordsPerPage', 25);
            $this->assertCount(25, Livewire::test($page)->assertSet('tableRecordsPerPage', 25)->instance()->getTableRecords());

            // Chosen when the lists still had it.
            session()->put((new $page)->getTablePerPageSessionKey(), 'all');
            $this->assertCount(10, Livewire::test($page)->assertSet('tableRecordsPerPage', 10)->instance()->getTableRecords());
        }
    }

    public function test_the_news_widget_keeps_its_number(): void
    {
        $test = Livewire::test(LatestNews::class)->set('tableRecordsPerPage', 'all');

        $this->assertCount(10, $test->instance()->getTableRecords());
    }

    public function test_the_gallery_still_loads_more(): void
    {
        foreach (range(1, 50) as $i) {
            Photo::factory()->create(['is_published' => true]);
        }

        $test = Livewire::test(ListPhotos::class)->assertSet('hasMore', true);
        $cursor = $test->get('cursorId');
        $test->call('loadMore')->assertDispatched('photos-loaded')->assertSet('hasMore', false);
        $this->assertNotSame($cursor, $test->get('cursorId'));
    }

    private function moreNews(int $count): void
    {
        $tag = Tag::where('slug', 'lion')->first();
        foreach (range(1, $count) as $i) {
            News::withoutEvents(fn () => News::factory()->create([
                'slug' => "more-$i",
                'date' => '2026-11-01',
                'source_url' => 'https://example.com/a',
                'content' => '<p>Текст</p>',
                'is_published' => true,
                'is_original' => true,
            ]))->tags()->attach($tag);
        }
    }
}
