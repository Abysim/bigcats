<?php

namespace App\Http\Controllers;

use App\Helpers\Slug;
use App\Models\Article;
use App\Traits\DownloadsImages;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class ArticleController extends Controller
{
    use DownloadsImages;

    public function create(Request $request)
    {
        $validator = $this->validateRequest($request);
        if ($validator->fails()) {
            return $this->validationErrorResponse($validator);
        }

        $frontpage = Article::frontpage()->first();
        if (!$frontpage) {
            return $this->errorResponse('Frontpage article not found', 500);
        }

        if ($request->boolean('update')) {
            return $this->updateArticle($request, $frontpage);
        }

        $article = $this->createArticle($request, $frontpage);
        if ($error = $this->contentTooLongResponse($article->content)) {
            return $error;
        }
        $imagePath = $this->downloadAndStoreImage($request->get('image'), 'articles');
        if (!$imagePath) {
            return $this->errorResponse('Failed to save image', 500);
        }
        $article->image = $imagePath;

        try {
            DB::transaction(function () use ($article, $request) {
                $article->save();
                $this->syncTags($request->get('tags'), $article);
            });
        } catch (QueryException $e) {
            if ($e->errorInfo[1] === self::MYSQL_DUPLICATE_ENTRY) {
                return $this->errorResponse('An article with a similar title already exists');
            }

            throw $e;
        }

        $article->setRelation('parent', $frontpage);

        return $this->successResponse($article);
    }

    protected function validateRequest(Request $request)
    {
        return Validator::make($request->all(), [
            'title' => 'required|string|max:255',
            'content' => 'required|string|max:100000',
            'image' => [$request->boolean('update') ? 'nullable' : 'required', 'url', 'max:2048', 'regex:/^https:\/\//i'],
            'image_caption' => 'required|string|max:500',
            'source_url' => 'url|max:1024',
            'source_name' => 'string|max:255',
            'tags' => 'required|array|min:1|max:20',
            'tags.*' => 'required|string|max:128',
            'update' => 'sometimes|boolean',
        ]);
    }

    protected function createArticle(Request $request, Article $frontpage)
    {
        $article = new Article();
        $article->parent_id = $frontpage->id;
        $article->title = $request->get('title');
        $article->slug = $this->generateUniqueSlug($request->get('title'), $frontpage->id);
        $article->content = $this->safeMarkdown($request->get('content'));
        $article->image_caption = $request->get('image_caption');
        $article->source_url = $request->get('source_url');
        $article->source_name = $request->get('source_name');
        $article->is_published = false;

        return $article;
    }

    protected function updateArticle(Request $request, Article $frontpage)
    {
        $matches = Article::where('parent_id', $frontpage->id)
            ->where('title', $request->get('title'))
            ->get();

        if ($matches->count() !== 1) {
            return $this->errorResponse(
                $matches->isEmpty() ? 'No matching article to update' : 'Ambiguous update target',
                $matches->isEmpty() ? 404 : 409
            );
        }

        $article = $matches->first();
        $article->content = $this->safeMarkdown($request->get('content'));
        if ($error = $this->contentTooLongResponse($article->content)) {
            return $error;
        }
        $article->image_caption = $request->get('image_caption');
        $article->source_url = $request->get('source_url');
        $article->source_name = $request->get('source_name');

        DB::transaction(function () use ($article, $request) {
            $article->save();
            $this->syncTags($request->get('tags'), $article);
        });

        $article->setRelation('parent', $frontpage);

        return $this->successResponse($article);
    }

    protected function generateUniqueSlug(string $title, int $parentId): string
    {
        $baseSlug = Slug::fromTitle($title);
        $slug = $baseSlug;
        $counter = 2;

        while (Article::where('parent_id', $parentId)->where('slug', $slug)->exists()) {
            if ($counter > 100) {
                $slug = $baseSlug . '-' . Str::random(6);
                break;
            }
            $slug = $baseSlug . '-' . $counter;
            $counter++;
        }

        return $slug;
    }

    protected function successResponse(Article $article)
    {
        return response()->json([
            'status' => 'success',
            'image' => $article->image ? asset(Storage::url($article->image)) : '',
            'url' => $article->getUrl(),
        ]);
    }
}
