<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\SiteServer;
use App\Mcp\Tools\ArtisanTool;
use App\Mcp\Tools\LogsTool;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class McpServerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.mcp.token' => 'secret-mcp-token']);
    }

    private function rpc(string $method, array $params = [], ?string $token = 'secret-mcp-token'): TestResponse
    {
        return $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params], [
            'Accept' => 'application/json, text/event-stream',
        ] + ($token === null ? [] : ['Authorization' => "Bearer $token"]));
    }

    public function test_without_or_with_a_wrong_token_answers_401(): void
    {
        foreach ([null, 'wrong'] as $token) {
            $response = $this->rpc('initialize', [], $token);

            $response->assertStatus(401);
            $this->assertStringContainsString('Bearer', (string) $response->headers->get('WWW-Authenticate'));
        }
    }

    public function test_bad_tokens_are_throttled_before_they_are_logged(): void
    {
        Log::spy();
        for ($i = 0; $i < 120; $i++) {
            $this->rpc('initialize', [], 'wrong');
        }

        $this->rpc('initialize', [], 'wrong')->assertStatus(429);
        Log::shouldHaveReceived('warning')->times(120);
    }

    public function test_unset_server_token_refuses_everyone(): void
    {
        config(['services.mcp.token' => null]);

        $this->rpc('initialize')->assertStatus(401);
        $this->rpc('initialize', [], '')->assertStatus(401);
    }

    public function test_the_token_gets_the_server_and_its_tools(): void
    {
        $this->rpc('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 't', 'version' => '1']])
            ->assertOk()->assertJsonPath('result.serverInfo.name', 'Big Cats site')
            ->assertJsonPath('result.protocolVersion', '2025-06-18')
            ->assertJsonPath('result.instructions', fn ($text) => str_contains((string) $text, 'site_admin_list'));

        $tools = collect($this->rpc('tools/list')->assertOk()->json('result.tools'))->keyBy('name');
        $this->assertEqualsCanonicalizing(
            ['site_admin_list', 'site_admin_get', 'site_admin_save', 'site_admin_delete', 'logs', 'artisan', 'deploy'],
            $tools->keys()->all()
        );
        $this->assertTrue($tools['site_admin_list']['annotations']['readOnlyHint']);
        $this->assertTrue($tools['site_admin_get']['annotations']['readOnlyHint']);
        $this->assertTrue($tools['logs']['annotations']['readOnlyHint']);
        foreach (['site_admin_save', 'site_admin_delete', 'artisan', 'deploy'] as $name) {
            $this->assertTrue($tools[$name]['annotations']['destructiveHint'], $name);
        }
    }

    /**
     * The gateway asks tools/list and forwards tools/call without an initialize of its own, passing on only
     * the client's MCP-Protocol-Version header. laravel/mcp 1.x treats such requests as legacy ones.
     */
    public function test_gateway_style_requests_work_without_a_handshake(): void
    {
        $headers = [
            'Accept' => 'application/json, text/event-stream',
            'Authorization' => 'Bearer secret-mcp-token',
            'MCP-Protocol-Version' => '2025-06-18',
        ];

        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 'gw', 'method' => 'tools/list', 'params' => (object) []], $headers)
            ->assertOk()->assertJsonPath('result.tools.0.name', fn ($name) => is_string($name));

        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'logs', 'arguments' => (object) []]], $headers)
            ->assertOk()->assertJsonMissingPath('error')->assertJsonPath('result.isError', false);
    }

    public function test_the_2026_07_28_protocol_needs_matching_headers(): void
    {
        $meta = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => (object) []];
        $body = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => $meta]];
        $headers = ['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer secret-mcp-token'];

        $this->postJson('/mcp', $body, $headers)->assertStatus(400);
        $this->postJson('/mcp', $body, $headers + ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/list'])
            ->assertOk()->assertJsonPath('result.tools.0.name', fn ($name) => is_string($name));
    }

    public function test_logs_list_read_grep_and_scrub_secrets(): void
    {
        config(['services.mcp.token' => 'secret-mcp-token-value']);
        \App\Mcp\Secrets::forget();
        $dir = storage_path('logs');
        File::ensureDirectoryExists($dir);
        file_put_contents("$dir/mcp-test.log", "one\nwith secret-mcp-token-value in it\nthree\n");
        try {
            SiteServer::tool(LogsTool::class)->assertSee('mcp-test.log');
            SiteServer::tool(LogsTool::class, ['file' => 'mcp-test.log', 'lines' => 2])
                ->assertSee('three')->assertDontSee('one\n')->assertSee('<secret>')->assertDontSee('secret-mcp-token-value');
            SiteServer::tool(LogsTool::class, ['file' => 'mcp-test.log', 'grep' => 'thr'])->assertSee('three')->assertDontSee('with');
            SiteServer::tool(LogsTool::class, ['file' => '../.env'])->assertHasErrors();
            SiteServer::tool(LogsTool::class, ['file' => 'public_html/../.env'])->assertHasErrors();
            SiteServer::tool(LogsTool::class, ['file' => 'nope.log'])->assertHasErrors(['no log file nope.log']);
        } finally {
            @unlink("$dir/mcp-test.log");
            \App\Mcp\Secrets::forget();
        }
    }

    public function test_artisan_runs_only_the_listed_commands_and_reads_output(): void
    {
        SiteServer::tool(ArtisanTool::class, ['command' => 'migrate'])->assertHasErrors();
        SiteServer::tool(ArtisanTool::class, ['command' => 'tokens:manage'])->assertHasErrors();
        SiteServer::tool(ArtisanTool::class, ['command' => 'config:cache', 'args' => '--env=testing'])->assertHasErrors();
        SiteServer::tool(ArtisanTool::class, ['command' => 'config:cache', 'args' => '--env testing'])->assertHasErrors();
        SiteServer::tool(ArtisanTool::class, ['command' => 'sitemap:generate', 'args' => '1766000000 --env'])->assertHasErrors();
        SiteServer::tool(ArtisanTool::class, ['output' => '../../.env'])->assertHasErrors();
        SiteServer::tool(ArtisanTool::class, ['output' => '20261219-100000-abcdef'])->assertHasErrors(['no run 20261219-100000-abcdef']);

        $dir = storage_path('app/mcp-artisan');
        File::ensureDirectoryExists($dir);
        file_put_contents("$dir/20261219-100000-abcdef.log", "Configuration cached successfully.\n");
        try {
            SiteServer::tool(ArtisanTool::class, ['output' => '20261219-100000-abcdef'])
                ->assertSee('"running":false')->assertSee('Configuration cached');
        } finally {
            @unlink("$dir/20261219-100000-abcdef.log");
        }
    }

    public function test_artisan_starts_a_command_in_the_background(): void
    {
        config(['deploy.php' => PHP_BINARY]);
        $response = SiteServer::tool(ArtisanTool::class, ['command' => 'view:clear']);
        $response->assertHasNoErrors()->assertSee('"run":');
        $dir = storage_path('app/mcp-artisan');
        $log = collect(File::glob("$dir/*.cmd"))->first(fn ($f) => trim(file_get_contents($f)) === 'view:clear');
        $this->assertNotNull($log);
        $run = basename($log, '.cmd');
        for ($i = 0; $i < 50 && !str_contains((string) @file_get_contents("$dir/$run.log"), 'cleared'); $i++) {
            usleep(100000);
        }
        try {
            $this->assertStringContainsString('cleared', file_get_contents("$dir/$run.log"));
        } finally {
            foreach (['log', 'pid', 'cmd'] as $ext) {
                @unlink("$dir/$run.$ext");
            }
        }
    }
}
