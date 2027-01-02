<?php

namespace Tests\Feature;

use App\Mcp\Attachment;
use App\Mcp\OAuth;
use App\Models\Category;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfaceSale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class McpTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $client;

    private array $tokens;

    private const DEV = OAuth::DEV.'/api/mcp/';

    private const VERIFY = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';

    private const FILE = ['download_url' => 'https://files.oaiusercontent.com/fixture', 'file_id' => 'test'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->user = User::factory()->create();
        UserRole::create(['user_id' => $this->user->id, 'role' => 'developer']);
        $this->client = $this->postJson(OAuth::ISSUER.'/oauth/register', ['redirect_uris' => [OAuth::CALLBACK], 'token_endpoint_auth_method' => 'none'])
            ->assertCreated()->json('client_id');
    }

    private function decision(string $action, string $pending = '')
    {
        Sanctum::actingAs($this->user);

        return $this->postJson(self::DEV.'decision', compact('action', 'pending'), ['Origin' => OAuth::DEV, 'Authorization' => 'Bearer fake']);
    }

    private function authorize(string $scope = 'watchfaces.read drafts.write'): array
    {
        $params = ['client_id' => $this->client, 'redirect_uri' => OAuth::CALLBACK, 'response_type' => 'code', 'state' => 'test-state',
            'code_challenge_method' => 'S256', 'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', self::VERIFY, true)), '+/', '-_'), '='),
            'resource' => OAuth::URL, 'scope' => $scope];
        $pending = $this->get(self::DEV.'authorize?'.http_build_query($params))->assertOk()->viewData('pending');
        $redirect = $this->decision('approve', $pending)->assertOk()->json('redirect');
        parse_str(parse_url($redirect, PHP_URL_QUERY), $query);
        $this->assertSame(OAuth::ISSUER, $query['iss']);
        $this->assertSame('test-state', $query['state']);

        return ['grant_type' => 'authorization_code', 'code' => $query['code'], 'client_id' => $this->client,
            'redirect_uri' => OAuth::CALLBACK, 'code_verifier' => self::VERIFY, 'resource' => OAuth::URL];
    }

    private function connect(string $scope = 'watchfaces.read drafts.write'): void
    {
        $this->tokens = $this->post(OAuth::ISSUER.'/oauth/token', $this->authorize($scope))->assertOk()->json();
    }

    private function rpc(string $name, array $arguments = [])
    {
        return $this->postJson(OAuth::URL, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => compact('name', 'arguments')], ['Authorization' => 'Bearer '.($this->tokens['access_token'] ?? 'invalid')]);
    }

    private function tool(string $name, array $args = []): array
    {
        $res = $this->rpc($name, $args)->assertOk()->json('result');
        $this->assertFalse($res['isError'] ?? false, $res['content'][0]['text']);

        return json_decode($res['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
    }

    private function draft(): array
    {
        $category = Category::firstOrCreate(['slug' => 'test'], ['name' => 'Test', 'type' => 'watchface', 'sort_order' => 1]);

        return $this->tool('create_draft', ['title' => 'Fixture', 'description' => 'Test', 'category_id' => $category->id,
            'market' => 'CIS', 'price_rub' => 0, 'request_key' => 'draft']);
    }

    public function test_discovery_and_boundary(): void
    {
        $this->get(self::DEV.'access')->assertOk()->assertSee('Add custom MCP server')->assertSee(OAuth::URL);
        $this->getJson(OAuth::ISSUER.'/.well-known/oauth-protected-resource/mcp')->assertJsonPath('resource', OAuth::URL);
        $this->getJson(OAuth::ISSUER.'/.well-known/oauth-authorization-server')->assertJsonPath('issuer', OAuth::ISSUER);
        $this->postJson(OAuth::ISSUER.'/oauth/register', ['redirect_uris' => ['https://example.org/']])->assertStatus(400);
        $this->postJson(OAuth::URL, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk()->assertJsonCount(8, 'result.tools');
        $this->postJson(OAuth::URL, ['jsonrpc' => '2.0', 'method' => 'tools/call', 'params' => ['name' => 'create_draft']])->assertStatus(202);
        $this->assertDatabaseCount('watchfaces', 0);
        $this->rpc('list_watchfaces')->assertUnauthorized()->assertHeader('WWW-Authenticate');
        $this->postJson(OAuth::URL, [], ['Origin' => 'https://example.org'])->assertForbidden();
        $this->connect('watchfaces.read');
        $this->tool('categories');
        $this->rpc('create_draft')->assertForbidden();
        $this->rpc('list_watchfaces', ['developer_id' => 2])->assertJsonPath('result.isError', true);
        $this->user->update(['developer_banned_at' => now()]);
        $this->rpc('list_watchfaces')->assertUnauthorized();
    }

    public function test_pkce_audience_rotation_and_revocation(): void
    {
        $url = OAuth::ISSUER.'/oauth/token';
        $p = $this->authorize();
        $this->post($url, ['code_verifier' => str_repeat('a', 50)] + $p)->assertStatus(400);
        $p = $this->authorize();
        $this->post($url, ['resource' => 'https://example.org'] + $p)->assertStatus(400);
        $token = $this->post($url, $p)->assertOk()->json();
        $this->post($url, $p)->assertStatus(400);
        $refresh = ['grant_type' => 'refresh_token', 'client_id' => $this->client, 'refresh_token' => $token['refresh_token']];
        $this->tokens = $this->post($url, $refresh)->assertOk()->json();
        $this->post($url, $refresh)->assertStatus(400);
        $this->tool('list_watchfaces');
        $this->decision('revoke')->assertOk();
        $this->rpc('list_watchfaces')->assertUnauthorized();
        $this->post($url, ['refresh_token' => $this->tokens['refresh_token']] + $refresh)->assertStatus(400);
    }

    public function test_draft_isolation_retries_and_revision(): void
    {
        $this->connect();
        $draft = $this->draft();
        $this->assertSame('draft', $draft['status']);
        $this->assertSame($draft['id'], $this->draft()['id']);
        $id = $draft['id'];
        $edit = ['id' => $id, 'revision' => $draft['revision'], 'title' => 'Edited'];
        $this->tool('edit_draft', $edit);
        $this->rpc('edit_draft', $edit)->assertJsonPath('result.isError', true);
        $this->assertDatabaseHas('watchface_translations', ['watchface_id' => $id, 'title' => 'Edited', 'description' => 'Test']);
        $w = Watchface::findOrFail($id);
        $w->update(['status' => 'published']);
        $this->rpc('edit_draft', $edit)->assertJsonPath('result.isError', true);
        $w->update(['status' => 'draft', 'developer_id' => User::factory()->create()->id]);
        $this->assertEmpty($this->tool('list_watchfaces')['items']);
        foreach (['get_watchface', 'edit_draft'] as $name) {
            $this->rpc($name, $name === 'edit_draft' ? $edit : compact('id'))->assertJsonPath('result.isError', true);
        }
    }

    public function test_stats_filter(): void
    {
        $this->connect();
        $id = $this->draft()['id'];
        foreach ([[], ['refunded_at' => now()], ['is_admin_grant' => true], ['developer_id' => User::factory()->create()->id]] as $extra) {
            WatchfaceSale::create($extra + ['developer_id' => $this->user->id, 'watchface_id' => $id, 'currency' => 'RUB', 'price' => 100, 'developer_revenue' => 70, 'confirmed_at' => now()]);
        }
        $today = now('Europe/Moscow')->toDateString();
        $s = $this->tool('statistics', ['from' => $today, 'to' => $today]);
        $this->assertEquals(70, $s['developer_rub']);
        $this->assertEquals(1, $s['sales']);
        $this->rpc('statistics', ['from' => '2020-01-01', 'to' => '2026-01-01'])->assertJsonPath('result.isError', true);
    }

    public function test_upload_boundaries_and_image(): void
    {
        $this->connect();
        $id = $this->draft()['id'];
        $args = ['id' => $id, 'kind' => 'icon', 'files' => [self::FILE], 'request_key' => 'img'];
        foreach (['https://127.0.0.1/a', 'https://files.oaiusercontent.com@localhost/a', 'https://files.oaiusercontent.com.evil.test/a', 'file:///etc/hosts'] as $url) {
            $this->rpc('upload_files', ['files' => [['download_url' => $url] + self::FILE]] + $args)->assertJsonPath('result.isError', true);
        }
        $this->app->instance(Attachment::class, new class extends Attachment
        {
            public function download(string $url, string $path, int $limit, int $seconds): void
            {
                imagepng(imagecreatetruecolor(512, 512), $path);
            }
        });
        $job = $this->tool('upload_files', $args);
        $this->assertSame($job, $this->tool('upload_files', $args));
        $this->assertSame('attached', $this->tool('upload_status', $job)['state']);
        $this->assertSame(1, $this->tool('get_watchface', compact('id'))['files']['icon']);
        $this->rpc('upload_files', ['request_key' => 'other'] + $args)->assertJsonPath('result.isError', true);
    }

    public function test_revocation_prevents_an_already_queued_download(): void
    {
        $this->connect();
        $id = $this->draft()['id'];
        \Illuminate\Support\Facades\Queue::fake();
        $job = $this->tool('upload_files', ['id' => $id, 'kind' => 'icon', 'files' => [self::FILE], 'request_key' => 'deferred']);
        $this->assertSame('queued', $this->tool('upload_status', $job)['state']);
        $this->decision('revoke')->assertOk();
        $attachment = $this->createMock(Attachment::class);
        $attachment->expects($this->never())->method('download');
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Mcp\UploadJob::class, function ($queued) use ($attachment) {
            $queued->handle($attachment);

            return true;
        });
        $this->connect();
        $this->assertSame('failed', $this->tool('upload_status', $job)['state']);
        $this->assertDatabaseCount('uploads', 0);
    }

    public function test_signed_fixture_if_supplied(): void
    {
        if (! getenv('MCP_TEST_APK')) {
            $this->markTestSkipped('Provide a synthetic signed org.example.mcpcheck WFF fixture.');
        }
        $this->connect();
        $id = $this->draft()['id'];
        $this->app->instance(Attachment::class, new class extends Attachment
        {
            public function download(string $url, string $path, int $limit, int $seconds): void
            {
                copy(getenv('MCP_TEST_APK'), $path);
            }
        });
        $args = ['id' => $id, 'kind' => 'apk', 'files' => [self::FILE], 'request_key' => 'apk', 'package_name' => 'org.example.mcpcheck'];
        $job = $this->tool('upload_files', $args);
        $status = $this->tool('upload_status', $job);
        $this->assertSame('attached', $status['state'], $status['error'] ?? '');
        $w = $this->tool('get_watchface', compact('id'));
        $this->assertSame('org.example.mcpcheck', $w['package_name']);
        $this->assertSame((bool) config('wff.enabled'), $w['wff_validated'], $w['wff_status'] ?? 'no status');
        $this->assertSame(1, $w['files']['wff']);
    }
}
