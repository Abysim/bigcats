<?php

namespace App\Mcp\Tools;

use App\Mcp\AdminRecords;
use App\Mcp\Secrets;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class AdminSaveTool extends SiteTool
{
    protected string $name = 'site_admin_save';

    protected string $description = 'Saves a record as the admin panel\'s Create page (no id) or Edit page (with id) does, with the form\'s fields and rules, and the table\'s Published / Original toggles (an edit with only is_published or is_original). On edit only the fields given change. Fields: news: date (Y-m-d), title, content (HTML), image, image_caption, source_name, source_url, tags (tag ids, replaces the list), is_original, slug, is_published. article: priority, title, image, image_caption, resume, content (HTML), parent_id, slug, is_published. photo: name, author_name, flickr_link, thumbnail_url, thumbnail_width, thumbnail_height, tags, is_published. tag: slug, name, parent_id, type_id. tag_type: name. content is cleaned with the site\'s HTML sanitizer (scripts and event handlers are removed); source_url and the photo links must be http(s) addresses. On create an empty slug is made from the title, as the form does; image is the path of a file already on the public disk (e.g. news/abc.jpg): there is no upload here. Creating news rebuilds the sitemap, as in the admin. Acts right away, as the Save button: use it when the user asks.';

    public function handle(Request $request): Response
    {
        $v = Validator::validate($this->input($request), [
            'type' => ['required', Rule::in(AdminRecords::TYPES)],
            'id' => 'integer|min:1',
            'fields' => 'required|array|min:1',
        ]);
        array_walk_recursive($v['fields'], function ($value) {
            if (is_string($value) && Secrets::hasPlaceholder($value)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['fields' => 'a value holds ' . Secrets::PLACEHOLDER . ': write the real value, not the masked one']);
            }
        });
        try {
            $result = AdminRecords::save($v['type'], $v['id'] ?? null, $v['fields']);
        } catch (ModelNotFoundException) {
            return Response::error("no {$v['type']} {$v['id']}");
        }
        $this->note((isset($v['id']) ? 'edited' : 'created') . " {$v['type']} {$result['record']['id']}: " . (implode(', ', $result['changed']) ?: 'nothing changed'));

        return $this->json($result);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()->enum(AdminRecords::TYPES)->required(),
            'id' => $schema->integer()->min(1)->description('The record to edit; leave out to create one.'),
            'fields' => $schema->object()->required()->description('Form fields to set, e.g. {"is_published": false} or {"title": "...", "tags": [3, 7]}.'),
        ];
    }
}
