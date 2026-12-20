<?php

namespace App\Mcp;

use App\Models\Article;
use App\Models\News;
use App\Models\Photo;
use App\Models\Tag;
use App\Models\TagType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The admin panel's resources (app/Filament/Resources) for the MCP admin tools: the same lists, form fields and
 * rules, the Create and Edit pages' save, the table's toggles and the Delete actions. Keep it in step with the
 * resources when a form changes.
 */
class AdminRecords
{
    public const TYPES = ['news', 'article', 'photo', 'tag', 'tag_type'];

    private const MODELS = [
        'news' => News::class,
        'article' => Article::class,
        'photo' => Photo::class,
        'tag' => Tag::class,
        'tag_type' => TagType::class,
    ];

    /** The table's default order and its searchable columns. */
    private const TABLES = [
        'news' => ['sort' => ['date', 'desc'], 'search' => ['title', 'source_name']],
        'article' => ['sort' => ['priority', 'asc'], 'search' => ['title', 'slug']],
        'photo' => ['sort' => ['created_at', 'desc'], 'search' => ['name', 'author_name']],
        'tag' => ['sort' => ['name', 'asc'], 'search' => ['name', 'slug']],
        'tag_type' => ['sort' => ['id', 'asc'], 'search' => ['name']],
    ];

    /** The table's columns, shown by site_admin_list. */
    private const COLUMNS = [
        'news' => ['id', 'date', 'title', 'source_name', 'image', 'is_original', 'is_published'],
        'article' => ['id', 'priority', 'title', 'parent_id', 'slug', 'image', 'is_published'],
        'photo' => ['id', 'name', 'author_name', 'thumbnail_url', 'is_published', 'created_at'],
        'tag' => ['id', 'slug', 'name', 'short_name', 'parent_id', 'type_id'],
        'tag_type' => ['id', 'name'],
    ];

    /** Types whose form has the tags select. */
    private const TAGGED = ['news', 'photo'];

    public static function model(string $type): Model
    {
        $class = self::MODELS[$type];

        return new $class();
    }

    public static function find(string $type, int $id): Model
    {
        return self::model($type)->newQuery()->findOrFail($id);
    }

    /** The admin table: default order, search over the searchable columns, a page of rows. */
    public static function list(string $type, ?string $search, int $page, int $perPage): array
    {
        $query = self::model($type)->newQuery();
        if (in_array($type, self::TAGGED, true)) {
            $query->with('tags:id,name');
        }
        if ($search !== null) {
            $query->where(function (Builder $q) use ($type, $search) {
                foreach (self::TABLES[$type]['search'] as $column) {
                    $q->orWhere($column, 'like', '%' . addcslashes($search, '%_\\') . '%');
                }
                if (in_array($type, self::TAGGED, true)) {
                    $q->orWhereHas('tags', fn (Builder $t) => $t->where('name', 'like', '%' . addcslashes($search, '%_\\') . '%'));
                }
            });
        }
        [$column, $direction] = self::TABLES[$type]['sort'];
        $total = (clone $query)->count();
        $rows = $query->orderBy($column, $direction)->orderByDesc('id')->forPage($page, $perPage)->get()
            ->map(function (Model $m) use ($type) {
                $row = [];
                foreach (self::COLUMNS[$type] as $c) {
                    $row[$c] = self::value($m->getAttribute($c));
                }
                if (in_array($type, self::TAGGED, true)) {
                    $row['tags'] = $m->tags->pluck('name')->all();
                }

                return $row;
            })->all();

        return ['type' => $type, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'rows' => $rows];
    }

    /** A record as its Edit page shows it: the form's fields, tags as ids and names. */
    public static function show(string $type, int $id): array
    {
        $m = self::find($type, $id);
        $out = ['type' => $type, 'id' => $m->getKey()];
        foreach (array_keys(self::rules($type, $m)) as $field) {
            if ($field === 'tags' || str_contains($field, '.')) {
                continue;
            }
            $out[$field] = self::value($m->getAttribute($field));
        }
        if (in_array($type, self::TAGGED, true)) {
            $out['tags'] = $m->tags()->get(['tags.id', 'tags.name'])->map(fn ($t) => ['id' => $t->id, 'name' => $t->name])->all();
        }
        if ($type === 'news') {
            $out['url'] = $m->getUrl();
        }
        $out['created_at'] = self::value($m->getAttribute('created_at'));
        $out['updated_at'] = self::value($m->getAttribute('updated_at'));

        return $out;
    }

    /**
     * The Create page (no $id) or the Edit page's save: the form's rules, then the same model save, so the models'
     * own events run (creating news rebuilds the sitemap). On edit only the given fields change; a required field
     * can't be emptied. The table's toggles are this with is_published or is_original alone.
     *
     * @return array{record: array, changed: list<string>}
     */
    public static function save(string $type, ?int $id, array $fields): array
    {
        $record = $id === null ? self::model($type) : self::find($type, $id);
        $rules = self::rules($type, $id === null ? null : $record);
        $unknown = array_diff(array_keys($fields), array_keys(array_filter($rules, fn ($k) => !str_contains($k, '.'), ARRAY_FILTER_USE_KEY)));
        if ($unknown !== []) {
            throw ValidationException::withMessages(['fields' => 'not a field of the ' . $type . ' form: ' . implode(', ', $unknown)]);
        }

        // The form fills an empty slug from the title (Str::slug in the site's locale) on create.
        $titleField = ['news' => 'title', 'article' => 'title'][$type] ?? null;
        if ($id === null && $titleField && empty($fields['slug']) && !empty($fields[$titleField])) {
            $fields['slug'] = Str::slug($fields[$titleField], language: config('app.locale'));
        }
        if ($id === null) {
            // The form's defaults.
            $fields += ['news' => ['is_published' => true, 'is_original' => false], 'article' => ['is_published' => true, 'priority' => 0],
                'photo' => ['is_published' => true]][$type] ?? [];
        } else {
            // A partial edit: required rules only for what is sent.
            $rules = array_filter($rules, fn ($k) => array_key_exists(explode('.', $k)[0], $fields), ARRAY_FILTER_USE_KEY);
        }

        $data = Validator::make($fields, $rules)->validate();
        self::checkUnique($type, $record, $data);
        // The editor's HTML is shown as HTML: clean it with the site's sanitizer (Filament's, or the app's own binding
        // of HtmlSanitizerInterface), so text an agent picked up can't put a script or event handler on the site.
        if (in_array($type, ['news', 'article'], true) && is_string($data['content'] ?? null)) {
            $data['content'] = Str::sanitizeHtml($data['content']);
        }
        $tags = array_key_exists('tags', $data) ? array_map('intval', $data['tags'] ?? []) : null;
        unset($data['tags']);

        $before = $id === null ? [] : $record->only(array_keys($data));
        DB::transaction(function () use ($record, $data, $tags) {
            $record->fill($data)->save();
            if ($tags !== null) {
                $record->tags()->sync($tags);
            }
        });
        $changed = $id === null ? array_keys($data) : array_keys(array_filter($data, fn ($v, $k) => self::value($before[$k] ?? null) !== self::value($record->getAttribute($k)), ARRAY_FILTER_USE_BOTH));
        if ($tags !== null) {
            $changed[] = 'tags';
        }

        return ['record' => self::show($type, $record->getKey()), 'changed' => array_values($changed)];
    }

    /**
     * The unique pairs: an article's slug under its parent (the form's unique rule) and a news item's date and slug
     * (the table's unique index, which the form leaves to the database).
     */
    private static function checkUnique(string $type, Model $record, array $data): void
    {
        $pair = ['article' => ['parent_id', 'slug'], 'news' => ['date', 'slug']][$type] ?? null;
        if ($pair === null || array_intersect($pair, array_keys($data)) === []) {
            return;
        }
        $query = $record->newQuery()->whereKeyNot($record->getKey() ?? 0);
        foreach ($pair as $column) {
            $value = array_key_exists($column, $data) ? $data[$column] : self::value($record->getAttribute($column));
            $value === null ? $query->whereNull($column) : $query->where($column, $value);
        }
        if ($other = $query->first()) {
            throw ValidationException::withMessages(['slug' => "slug: {$type} {$other->getKey()} already has this slug for the same " . $pair[0]]);
        }
    }

    /** The Delete actions: each record's own delete(), as DeleteBulkAction does. */
    public static function delete(string $type, array $ids): array
    {
        $deleted = [];
        foreach (self::model($type)->newQuery()->whereKey($ids)->get() as $m) {
            $label = $m->getAttribute('title') ?? $m->getAttribute('name');
            if ($m->delete()) {
                $deleted[] = ['id' => $m->getKey(), 'title' => $label];
            }
        }

        return ['type' => $type, 'deleted' => $deleted, 'missing' => array_values(array_diff($ids, array_column($deleted, 'id')))];
    }

    /** The form's fields and their rules (the resources' required, maxLength, numeric, url, unique). */
    public static function rules(string $type, ?Model $record): array
    {
        $image = ['nullable', 'string', 'max:255', function ($attr, $value, $fail) {
            if (!Storage::disk('public')->exists($value)) {
                $fail("$attr: no file $value on the public disk (an uploaded image's path, e.g. news/abc.jpg)");
            }
        }];
        $tagIds = ['tags' => ['nullable', 'array'], 'tags.*' => ['integer', 'distinct', Rule::exists('tags', 'id')]];
        $id = $record?->getKey();

        return match ($type) {
            'news' => [
                'date' => ['required', 'date_format:Y-m-d'],
                'title' => ['required', 'string', 'max:255'],
                'image' => $image,
                'image_caption' => ['nullable', 'string', 'max:1024'],
                'source_name' => ['nullable', 'string', 'max:255'],
                // Rendered as a link's href: only web addresses (no javascript: or data:).
                'source_url' => ['nullable', 'string', 'max:1024', 'url:http,https'],
                'content' => ['required', 'string'],
                'is_original' => ['required', 'boolean'],
                'slug' => ['required', 'string', 'max:255'],
                'is_published' => ['required', 'boolean'],
            ] + $tagIds,
            'article' => [
                'priority' => ['required', 'integer', 'min:0', 'max:4294967295'],
                'title' => ['required', 'string', 'max:255'],
                'image' => $image,
                'image_caption' => ['nullable', 'string', 'max:1024'],
                'resume' => ['nullable', 'string', 'max:4096'],
                'content' => ['nullable', 'string'],
                // Not itself or one of its children.
                'parent_id' => ['nullable', 'integer', Rule::exists('articles', 'id'),
                    Rule::notIn($record ? $record->getAllChildrenIds()->all() : [])],
                'slug' => ['required', 'string', 'max:255'],
                'is_published' => ['required', 'boolean'],
            ],
            'photo' => [
                'name' => ['required', 'string', 'max:255'],
                'author_name' => ['required', 'string', 'max:255'],
                'flickr_link' => ['required', 'url:http,https', 'max:1024', Rule::unique('photos', 'flickr_link')->ignore($id)],
                'thumbnail_url' => ['required', 'url:http,https', 'max:1024'],
                'thumbnail_width' => ['required', 'integer', 'min:1', 'max:65535'],
                'thumbnail_height' => ['required', 'integer', 'min:1', 'max:65535'],
                'is_published' => ['required', 'boolean'],
            ] + $tagIds,
            'tag' => [
                'slug' => ['required', 'string', 'max:255'],
                'name' => ['required', 'string', 'max:255', Rule::unique('tags', 'name')->ignore($id)],
                'parent_id' => ['nullable', 'integer', Rule::exists('tags', 'id'),
                    Rule::notIn($record ? $record->getAllChildrenIds()->all() : [])],
                'type_id' => ['required', 'integer', Rule::exists('tag_types', 'id')],
            ],
            'tag_type' => [
                'name' => ['required', 'string', 'max:255'],
            ],
        };
    }

    private static function value(mixed $v): mixed
    {
        if ($v instanceof \DateTimeInterface) {
            return $v->format($v->format('H:i:s') === '00:00:00' ? 'Y-m-d' : 'Y-m-d H:i:s');
        }

        return $v;
    }
}
