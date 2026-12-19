<?php

namespace App\Mcp\Tools;

use App\Mcp\AdminRecords;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class AdminDeleteTool extends SiteTool
{
    protected string $name = 'site_admin_delete';

    protected string $description = 'The admin panel\'s Delete action (the tables\' bulk "Delete selected"): deletes the records with these ids, each with its own delete(), as the panel does. It cannot be undone. Acts right away: use it when the user asks.';

    public function handle(Request $request): Response
    {
        $v = Validator::validate($this->input($request), [
            'type' => ['required', Rule::in(AdminRecords::TYPES)],
            'ids' => 'required|array|min:1|max:100',
            'ids.*' => 'integer|min:1|distinct',
        ]);
        $result = AdminRecords::delete($v['type'], array_map('intval', $v['ids']));
        if ($result['deleted']) {
            $this->note("deleted {$v['type']} " . implode(', ', array_column($result['deleted'], 'id')));
        }

        return $this->json($result);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()->enum(AdminRecords::TYPES)->required(),
            'ids' => $schema->array()->items($schema->integer()->min(1))->min(1)->max(100)->required(),
        ];
    }
}
