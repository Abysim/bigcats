<?php

namespace App\Models;

use App\Helpers\Description;
use App\Helpers\Thumbnail;
use App\Traits\HasChildren;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\HasBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RalphJSmit\Laravel\SEO\Support\HasSEO;
use RalphJSmit\Laravel\SEO\Support\SEOData;
use Spatie\Sitemap\Contracts\Sitemapable;
use Spatie\Sitemap\Tags\Url;

/**
 * @property int $id
 * @property int|null $parent_id
 * @property string $slug
 * @property int $priority
 * @property string $title
 * @property string $resume
 * @property string $content
 * @property string|null $image
 * @property string|null $image_caption
 * @property string|null $source_name
 * @property string|null $source_url
 * @property bool $is_published
 * @property bool $is_featured
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Article|null $parent
 * @property-read \Illuminate\Database\Eloquent\Collection<Article> $children
 * @property-read \Illuminate\Database\Eloquent\Collection<Tag> $tags
 */
class Article extends Model implements Sitemapable
{
    use HasFactory, HasBuilder, HasChildren, HasSEO;

    public const NAV_CACHE_KEY = 'nav_articles';
    public const MAX_DEPTH = 6;

    /**
     * The gallery of a species article: the height left for it in the right column, below the news, in px. Measured on
     * the live articles at the widest layout (from 1536 px), where the text is the shortest and the photos the tallest.
     */
    private const TEXT_HEIGHT = 0.27; // per character of the text
    private const NEWS_HEIGHT = 750; // what the news take beyond the article's main photo
    private const PHOTO_WIDTH = 312;
    private const PHOTO_FRAME = 90; // the author's name and the space around the photo
    private const MIN_PHOTOS = 2;
    private const MAX_PHOTOS = 24;

    protected $fillable = [
        'parent_id',
        'slug',
        'priority',
        'title',
        'resume',
        'content',
        'image',
        'image_caption',
        'source_name',
        'source_url',
        'is_published',
        'is_featured',
    ];

    protected $casts = [
        'id' => 'integer',
        'parent_id' => 'integer',
        'priority' => 'integer',
        'is_published' => 'boolean',
        'is_featured' => 'boolean',
    ];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Article::class, 'parent_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class);
    }

    public function children(): HasMany
    {
        return $this->hasMany(Article::class, 'parent_id');
    }

    public function featuredChildren(): HasMany
    {
        return $this->children()->published()->featured()->orderBy('priority');
    }

    public function scopeFeatured($query)
    {
        return $query->where('is_featured', true);
    }

    public function scopePublished($query)
    {
        return $query->where('is_published', true);
    }

    public function scopeFrontpage($query)
    {
        return $query->whereNull('parent_id');
    }

    public function isFrontpage(): bool
    {
        return $this->parent_id === null;
    }

    /**
     * The tags of the species this article is about: the species tag with the article's slug and the tags under it
     * (white lion under lion). Null unless this is a root species article: a child of the frontpage with such a tag.
     *
     * @return int[]|null
     */
    public function getSpeciesTagIds(): ?array
    {
        if (!$this->parent?->isFrontpage()) {
            return null;
        }

        return Tag::query()
            ->where('slug', $this->slug)
            ->whereHas('type', fn ($query) => $query->where('name', TagType::SPECIES))
            ->first()
            ?->getAllChildrenIds()
            ->all();
    }

    /**
     * Published photos of the species this article is about, for the gallery beside it: a random choice that stays the
     * same for a day, so that a series by one author does not fill the gallery. As many as fit beside the text, so that
     * the right column does not get longer than the article.
     *
     * Some photos carry several species' tags, such as a caracal also tagged as a lynx. Those that also have the tag
     * of another species' article are used only when the others are too few: the lynx article goes without caracals,
     * and the caracal one keeps all of its few photos.
     *
     * @return int[]
     */
    public function getSpeciesPhotoIds(): array
    {
        $tagIds = $this->getSpeciesTagIds();
        if ($tagIds === null) {
            return [];
        }

        $otherSpecies = Tag::query()
            ->whereNotIn('id', $tagIds)
            ->whereHas('type', fn ($query) => $query->where('name', TagType::SPECIES))
            ->whereIn('slug', static::query()->published()->where('parent_id', $this->parent_id)->select('slug'))
            ->pluck('id');

        $photos = Photo::query()
            ->select(['id', 'thumbnail_width', 'thumbnail_height'])
            ->where('is_published', true)
            ->whereHas('tags', fn ($query) => $query->whereIn('tags.id', $tagIds))
            ->withExists(['tags as has_other_species' => fn ($query) => $query->whereIn('tags.id', $otherSpecies)])
            ->orderBy('has_other_species')
            ->inRandomOrder(now()->format('Ymd'))
            ->limit(self::MAX_PHOTOS)
            ->get();

        $text = html_entity_decode(strip_tags((string) $this->content));
        $height = mb_strlen($text) * self::TEXT_HEIGHT - self::NEWS_HEIGHT;
        $ids = [];
        foreach ($photos as $photo) {
            $height -= self::PHOTO_WIDTH * $photo->thumbnail_height / max($photo->thumbnail_width, 1) + self::PHOTO_FRAME;
            if ($height < 0 && count($ids) >= self::MIN_PHOTOS) {
                break;
            }
            $ids[] = $photo->id;
        }

        return $ids;
    }

    /**
     * Set the parent relation on all loaded children in the given relation,
     * preventing N+1 when children call getUrl()/getAncestors().
     */
    public function wireChildrenParent(string $relation = 'children'): void
    {
        if ($this->relationLoaded($relation)) {
            $this->{$relation}->each(fn($child) => $child->setRelation('parent', $this));
        }
    }

    public function getUrl(): string
    {
        return '/' . $this->getAncestors()
            ->push($this)
            ->reject(fn($a) => $a->isFrontpage())
            ->pluck('slug')
            ->implode('/');
    }

    public function getAncestors(): \Illuminate\Support\Collection
    {
        $ancestors = collect();
        $article = $this->parent;
        while ($article) {
            $ancestors->prepend($article);
            $article = $article->parent;
        }
        return $ancestors;
    }

    public function getDynamicSEOData(): SEOData
    {
        $title = $this->isFrontpage() && ($homepageTitle = config('seo.title.homepage_title'))
            ? $homepageTitle
            : $this->title;

        return new SEOData(
            title: $title . ' | ' . config('app.name'),
            description: $this->getSEODescription(),
            image: $this->image ? Storage::url(Thumbnail::preview($this->image)) : null,
            url: $this->isFrontpage() ? url('/') : url($this->getUrl()),
            type: 'article',
            openGraphTitle: $title,
        );
    }

    /** The home page has no text of its own, so it names the species on its cards. */
    private function getSEODescription(): ?string
    {
        return Description::fromHtml($this->resume)
            ?? Description::fromHtml($this->content)
            ?? ($this->isFrontpage() ? Description::fromNames(
                config('seo.description.fallback'),
                $this->featuredChildren->map(fn (Article $child): string => Str::lcfirst($child->title)),
            ) : null);
    }

    public function toSitemapTag(): Url|string|array
    {
        return Url::create($this->getUrl())
            ->setLastModificationDate($this->updated_at);
    }
}
