<?php

namespace App\Models;

use App\Filament\App\Resources\NewsResource;
use App\Helpers\Description;
use App\Helpers\Thumbnail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\HasBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use RalphJSmit\Laravel\SEO\Support\HasSEO;
use RalphJSmit\Laravel\SEO\Support\SEOData;
use Spatie\Feed\Feedable;
use Spatie\Feed\FeedItem;
use Spatie\Sitemap\Contracts\Sitemapable;
use Spatie\Sitemap\Tags\Url;

/**
 * @property int $id
 * @property Carbon $date
 * @property string $year
 * @property string $month
 * @property string $day
 * @property string $slug
 * @property string $title
 * @property string $content
 * @property string $source_name
 * @property string $source_url
 * @property string $image
 * @property string $image_caption
 * @property string $author
 * @property bool $is_original
 * @property bool $is_published
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Collection|Tag[] $tags
 */
class News extends Model implements Feedable, Sitemapable
{
    use HasFactory, HasBuilder, HasSEO;

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'date',
        'slug',
        'title',
        'content',
        'source_name',
        'source_url',
        'image',
        'image_caption',
        'author',
        'is_original',
        'is_published',
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'id' => 'integer',
        'date' => 'date',
        'is_original' => 'boolean',
        'is_published' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class);
    }

    /**
     * The published root articles about the species this news is tagged with. The reverse of
     * Article::getSpeciesTagIds(): a species tag, or one above it (lion above white lion), has the article's slug.
     *
     * @return int[]
     */
    public function getSpeciesArticleIds(): array
    {
        $tags = $this->loadMissing('tags.type')->tags;
        while (($parentIds = $tags->pluck('parent_id')->filter()->diff($tags->modelKeys()))->isNotEmpty()) {
            $parents = Tag::query()->with('type')->whereKey($parentIds)->get();
            if ($parents->isEmpty()) {
                break; // a deleted parent
            }
            $tags = $tags->merge($parents);
        }

        $slugs = $tags->where('type.name', TagType::SPECIES)->pluck('slug');
        if ($slugs->isEmpty()) {
            return [];
        }

        // The site's root is the first article without a parent, as in ViewArticle.
        return Article::query()
            ->published()
            ->where('parent_id', Article::query()->frontpage()->first()?->id ?? 0)
            ->whereIn('slug', $slugs)
            ->pluck('id')
            ->all();
    }

    public function getDynamicSEOData(): SEOData
    {
        $seo = new SEOData(
            title: $this->title . ' | ' . config('app.name'),
            description: Description::fromHtml($this->content),
            image: Storage::url(Thumbnail::preview($this->image)),
            type: 'article',
            openGraphTitle: $this->date->format('d.m.Y') . ': '. $this->title,
        );

        if (!$this->is_original) {
            $seo->markAsNoIndex();
        }

        return $seo;
    }

    public function getUrl(): string
    {
        return NewsResource::getUrl('view', [
            'year' => $this->year,
            'month' => $this->month,
            'day' => $this->day,
            'record' => $this->slug,
        ], panel: 'app');
    }

    public function toFeedItem(): FeedItem
    {
        $link = $this->getUrl();

        return FeedItem::create()
            ->id($link)
            ->title($this->title)
            ->summary($this->getImageP() . $this->content)
            ->updated($this->updated_at)
            ->link($this->is_original ? $link : $this->source_url)
            ->authorName($this->is_original ? config('app.name') : $this->source_name)
            ->category(...$this->tags->pluck('name'));
    }

    public function getImageP(): string
    {
        if (!$this->image) {
            return '';
        }

        return '<p><img src="' . asset(Storage::url(Thumbnail::preview($this->image))) . '" alt="' . htmlspecialchars($this->image_caption) . '"></p>';
    }

    public static function getFeedItems(): Collection
    {
        return News::query()
            ->where('is_published', true)
            ->orderBy('date', 'desc')
            ->orderBy('updated_at', 'desc')
            ->limit(20)
            ->get();
    }

    public function toSitemapTag(): Url | string | array
    {
        $url = Url::create($this->getUrl())->setLastModificationDate($this->updated_at);

        if ($this->created_at->diffInDays() <= 2) {
            $url->addNews(config('app.name'), config('app.locale'), $this->title, $this->date);
        }

        return $url;
    }

    protected static function booted(): void
    {
        static::created(function (News $model) {
            // The news is saved already: a fault in the sitemap goes to the log and doesn't stop what follows, like its tags.
            rescue(fn () => Artisan::call('sitemap:generate', ['timestamp' => $model->created_at->timestamp]));
        });
    }
}
