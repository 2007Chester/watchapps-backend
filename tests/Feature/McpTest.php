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
        Storage::disk('public')->makeDirectory('uploads');
        $this->user = User::factory()->create(['email_verified_at' => now(), 'onboarding_completed' => true,
            'developer_verified_by_admin' => true, 'developer_request_status' => 'approved']);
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
        $this->postJson(OAuth::URL, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk()->assertJsonCount(14, 'result.tools');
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

    public function test_native_oauth_binds_the_exact_registered_callback_and_pkce(): void
    {
        $register = OAuth::ISSUER.'/oauth/register';
        $redirect = 'http://127.0.0.1:57385/callback';
        foreach (['http://127.0.0.1:80/callback', 'http://127.0.0.1:65536/callback',
            'http://localhost:57385/callback', 'http://127.0.0.1.example.org:57385/callback',
            'http://127.0.0.1:57385@other.invalid/callback', $redirect.'?x=1', $redirect.'#test', $redirect.'/next'] as $bad) {
            $this->postJson($register, ['redirect_uris' => [$bad]])->assertStatus(400);
        }
        $this->postJson($register, ['redirect_uris' => [OAuth::CALLBACK, $redirect]])->assertStatus(400);
        $client = $this->postJson($register, ['redirect_uris' => [$redirect], 'token_endpoint_auth_method' => 'none'])
            ->assertCreated()->assertJsonPath('redirect_uris.0', $redirect)->json('client_id');
        $params = ['client_id' => $client, 'redirect_uri' => $redirect, 'response_type' => 'code', 'state' => 'native-state',
            'code_challenge_method' => 'S256', 'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', self::VERIFY, true)), '+/', '-_'), '='),
            'resource' => OAuth::URL, 'scope' => 'watchfaces.read'];
        $authorize = fn ($changes) => $this->get(self::DEV.'authorize?'.http_build_query($changes + $params));
        $other = 'http://127.0.0.1:57386/callback';
        $authorize(['client_id' => $this->client])->assertStatus(400);
        $authorize(['redirect_uri' => $other])->assertStatus(400);
        $authorize(['redirect_uri' => OAuth::CALLBACK])->assertStatus(400);
        $authorize(['code_challenge_method' => 'plain'])->assertStatus(400);
        foreach (['deny', 'wrong_port', 'wrong_verifier', 'approve'] as $case) {
            $pending = $authorize([])->assertOk()->assertViewHas('desktop', true)->viewData('pending');
            $url = $this->decision($case === 'deny' ? 'deny' : 'approve', $pending)->assertOk()->json('redirect');
            $this->assertStringStartsWith($redirect.'?', $url);
            parse_str(parse_url($url, PHP_URL_QUERY), $q);
            $this->assertSame('native-state', $q['state']);
            $this->assertSame(OAuth::ISSUER, $q['iss']);
            if ($case === 'deny') {
                $this->assertSame('access_denied', $q['error']);
                $this->assertArrayNotHasKey('code', $q);

                continue;
            }
            $res = $this->post(OAuth::ISSUER.'/oauth/token', ['grant_type' => 'authorization_code', 'code' => $q['code'],
                'client_id' => $client, 'redirect_uri' => $case === 'wrong_port' ? $other : $redirect,
                'code_verifier' => $case === 'wrong_verifier' ? str_repeat('b', 60) : self::VERIFY, 'resource' => OAuth::URL]);
            if ($case !== 'approve') {
                $res->assertStatus(400);

                continue;
            }
            $this->tokens = $res->assertOk()->json();
            $this->assertSame(0, $this->tool('statistics', ['from' => '2026-12-21', 'to' => '2026-12-27'])['sales']);
            $this->rpc('create_draft')->assertForbidden();
        }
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

    public function test_client_can_request_additional_scopes_without_losing_statistics(): void
    {
        $base = 'Bearer resource_metadata="'.OAuth::ISSUER.'/.well-known/oauth-protected-resource/mcp"';
        $this->rpc('statistics')->assertUnauthorized()->assertHeader('WWW-Authenticate', $base.', scope="watchfaces.read"');
        $this->connect('watchfaces.read');
        $challenge = $base.', error="insufficient_scope", scope="watchfaces.read reviews.read"';
        $this->rpc('list_reviews')->assertForbidden()->assertHeader('WWW-Authenticate', $challenge)
            ->assertJsonPath('result._meta.mcp/www_authenticate.0', $challenge);
        $this->rpc('list_reviews')->assertForbidden();
        $this->connect('watchfaces.read reviews.read');
        $this->assertSame(0, $this->tool('list_reviews')['total']);
        $this->assertSame(0, $this->tool('statistics', ['from' => '2026-12-21', 'to' => '2026-12-27'])['sales']);
        $this->rpc('create_draft')->assertForbidden()->assertHeader('WWW-Authenticate',
            $base.', error="insufficient_scope", scope="watchfaces.read reviews.read drafts.write"');
    }

    public function test_moscow_calendar_week_boundaries(): void
    {
        $this->connect();
        $id = $this->draft()['id'];
        foreach (['20 23:59:59' => 7, '21 00:00:00' => 70, '27 23:59:59' => 140, '28 00:00:00' => 14] as $at => $income) {
            $sale = WatchfaceSale::create(['developer_id' => $this->user->id, 'watchface_id' => $id,
                'currency' => 'RUB', 'price' => $income / 0.7, 'developer_revenue' => $income, 'confirmed_at' => now()]);
            $sale->timestamps = false;
            $sale->created_at = '2026-12-'.$at;
            $sale->save();
        }
        $this->connect('watchfaces.read');
        $data = $this->tool('statistics', ['from' => '2026-12-21', 'to' => '2026-12-27']);
        $this->assertSame('Europe/Moscow', $data['timezone']);
        $this->assertSame(2, $data['sales']);
        $this->assertEquals(210, $data['developer_rub']);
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

    public function test_only_approved_developers_can_download_the_same_plugin_without_oauth_grants(): void
    {
        $disk = Storage::fake('local');
        $this->get(self::DEV.'access')->assertOk()->assertSee('Add ZIP file')->assertSee('Скачать плагин');
        $this->postJson(self::DEV.'decision', ['action' => 'download'], ['Origin' => OAuth::DEV])->assertUnauthorized();
        $this->decision('download')->assertStatus(503);
        $disk->put('mcp/watch-apps.zip', 'distribution-fixture');
        $this->postJson(self::DEV.'decision', ['action' => 'download'], ['Origin' => 'https://other.invalid', 'Authorization' => 'Bearer fake'])->assertForbidden();
        $this->connect('watchfaces.read');
        $this->decision('download')->assertOk()->assertDownload('watch-apps.zip')
            ->assertHeader('Content-Type', 'application/zip')->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertStreamedContent('distribution-fixture');
        $this->rpc('create_draft')->assertForbidden();
        $this->user = User::factory()->create(['email_verified_at' => now(), 'onboarding_completed' => true,
            'developer_verified_by_admin' => true, 'developer_request_status' => 'approved']);
        $this->decision('download')->assertForbidden();
        UserRole::create(['user_id' => $this->user->id, 'role' => 'developer']);
        $this->user->refresh();
        $this->decision('download')->assertOk()->assertStreamedContent('distribution-fixture');
        $this->user->forceFill(['developer_banned_at' => now()])->save();
        $this->decision('download')->assertForbidden();
    }

    public function test_incomplete_or_revoked_approval_blocks_every_stage(): void
    {
        foreach ([
            ['developer_request_status' => 'draft'], ['developer_request_status' => 'pending'], ['developer_request_status' => 'rejected'],
            ['developer_verified_by_admin' => false], ['onboarding_completed' => false], ['email_verified_at' => null],
            ['developer_banned_at' => now()], ['banned_at' => now()],
        ] as $missing) {
            $saved = $this->user->only(array_keys($missing));
            $this->user->forceFill($missing)->save();
            $this->decision('account')->assertForbidden();
            $this->decision('download')->assertForbidden();
            $this->decision('approve', 'unused')->assertForbidden();
            $this->user->forceFill($saved)->save();
        }
        $this->connect();
        $code = $this->authorize();
        $this->user->update(['developer_request_status' => 'pending']);
        $this->post(OAuth::ISSUER.'/oauth/token', $code)->assertStatus(400);
        $this->rpc('list_watchfaces')->assertUnauthorized();
        $this->post(OAuth::ISSUER.'/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $this->client, 'refresh_token' => $this->tokens['refresh_token']])->assertStatus(400);
        $this->decision('revoke')->assertOk();
        $this->user->update(['developer_request_status' => 'approved']);
        $this->rpc('list_watchfaces')->assertUnauthorized();
    }

    private function listing(): array
    {
        $cat = Category::firstOrCreate(['slug' => 'analog'], ['name' => 'Analog', 'type' => 'watchface', 'sort_order' => 1]);

        return ['title' => 'MCP sample', 'description' => 'Full description', 'category_id' => $cat->id, 'market' => 'CIS',
            'price' => 0, 'currency' => 'RUB', 'request_key' => 'full'];
    }

    public function test_payment_approval_currency_and_discount(): void
    {
        $this->connect();
        $a = ['price' => 2.99, 'currency' => 'EUR', 'discount_percent' => 25, 'discount_start_at' => now()->addDay()->toDateString(),
            'discount_end_at' => now()->addDays(3)->toDateString()] + $this->listing();
        $this->user->update(['payment_details' => ['fixture' => true]]);
        $this->rpc('create_draft', $a)->assertJsonPath('result.isError', true);
        $this->assertDatabaseCount('watchfaces', 0);
        $this->user->update(['payment_approved_by_admin' => true]);
        $this->rpc('create_draft', ['price' => 0] + $a)->assertJsonPath('result.isError', true);
        $this->rpc('create_draft', ['discount_end_at' => 'bad-date'] + $a)->assertJsonPath('result.isError', true);
        $w = $this->tool('create_draft', $a);
        $this->assertSame('EUR', $w['price_currency']);
        $this->assertEquals(2.99, $w['price_input']);
        $this->assertSame(25, $w['discount_percent']);
        $this->assertSame($a['discount_start_at'], $w['discount_start_at']);
        $this->assertContains('promo', $w['missing_required']);
    }

    public function test_rejected_zip_and_incomplete_direct_files_create_no_draft(): void
    {
        $this->connect();
        $a = $this->listing() + ['package_name' => 'org.example.mcpcheck', 'files' => [self::FILE]];
        $this->rpc('import_watchface', ['roles' => ['apk', 'icon', 'promo', 'promo', 'watch_screenshot']] + $a)->assertJsonPath('result.isError', true);
        $this->app->instance(Attachment::class, new class extends Attachment
        {
            public function download(string $url, string $path, int $limit, int $seconds): void
            {
                $zip = new \ZipArchive;
                $zip->open($path, \ZipArchive::OVERWRITE);
                $zip->addFromString('../icon.png', 'no');
                $zip->close();
            }
        });
        $job = $this->tool('import_watchface', $a);
        $status = $this->tool('upload_status', $job);
        $this->assertSame('failed', $status['state']);
        $this->assertStringContainsString('Unsafe ZIP path', $status['error']);
        $this->assertDatabaseCount('watchfaces', 0);
        $this->assertDatabaseCount('uploads', 0);
    }

    public function test_revoked_developer_cannot_run_pending_import(): void
    {
        $this->connect();
        \Illuminate\Support\Facades\Queue::fake();
        $this->tool('import_watchface', $this->listing() + ['package_name' => 'org.example.mcpcheck', 'files' => [self::FILE]]);
        $this->user->update(['developer_verified_by_admin' => false]);
        $attachment = $this->createMock(Attachment::class);
        $attachment->expects($this->never())->method('download');
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Mcp\UploadJob::class, function ($queued) use ($attachment) {
            $queued->handle($attachment);

            return true;
        });
        $this->assertDatabaseCount('watchfaces', 0);
    }

    private function sampleFiles(): array
    {
        if (! getenv('MCP_TEST_APK')) {
            $this->markTestSkipped('Provide a synthetic signed org.example.mcpcheck WFF fixture.');
        }
        $image = function (int $width, int $height, string $format = 'png') {
            $im = imagecreatetruecolor($width, $height);
            imagefill($im, 0, 0, imagecolorallocate($im, 12, 120, 51));
            ob_start();
            ('image'.$format)($im);

            return ob_get_clean();
        };
        $chunk = fn ($type, $data) => $type.pack('V', strlen($data)).$data.(strlen($data) % 2 ? "\0" : '');
        $side = chr(95).chr(0).chr(0);
        $frame = str_repeat(chr(0), 6).$side.$side.pack('V', 100).substr($image(96, 96, 'webp'), 12);
        $animation = $chunk('RIFF', 'WEBP'.$chunk('VP8X', pack('V', 2).$side.$side).$chunk('ANIM', str_repeat(chr(0), 6)).str_repeat($chunk('ANMF', $frame), 2));

        return ['model.apk' => file_get_contents(getenv('MCP_TEST_APK')), 'icon.png' => $image(512, 512),
            'gallery/10.jpg' => $image(432, 768, 'jpeg'), 'gallery/2.png' => $image(432, 768),
            'watch/1.jpg' => $image(450, 450, 'jpeg'), 'aod/1.png' => $image(450, 450), 'animated-icon.webp' => $animation, 'push.png' => $image(720, 480)];
    }

    public function test_complete_zip_with_all_media_and_wff(): void
    {
        $this->connect();
        $sample = $this->sampleFiles();
        $this->app->instance(Attachment::class, new class($sample) extends Attachment
        {
            public function __construct(private array $sample) {}

            public function download(string $url, string $path, int $limit, int $seconds): void
            {
                $zip = new \ZipArchive;
                $zip->open($path, \ZipArchive::OVERWRITE);
                foreach ($this->sample as $name => $content) {
                    $zip->addFromString('WatchApps/'.$name, $content);
                }
                $zip->close();
            }
        });
        $a = $this->listing() + ['package_name' => 'org.example.mcpcheck', 'files' => [self::FILE]];
        $job = $this->tool('import_watchface', $a);
        $this->assertSame($job, $this->tool('import_watchface', $a));
        $status = $this->tool('upload_status', $job);
        $this->assertSame('attached', $status['state'], $status['error'] ?? '');
        $card = $this->tool('get_watchface', ['id' => $status['id'], 'include_text' => true]);
        $this->assertSame('draft', $card['status']);
        $this->assertSame($a['description'], $card['ru']['description']);
        $this->assertSame(2, $card['promo_count']);
        $this->assertSame([], $card['missing_optional']);
        $this->assertSame(config('wff.enabled') ? [] : ['wff_validation'], $card['missing_required']);
        $this->assertSame($a['package_name'], $card['package_name']);
        $w = Watchface::findOrFail($card['id']);
        $this->assertTrue(str_ends_with($w->files->firstWhere('type', 'screenshot')->upload->original_name, '.png'));
        $this->assertSame(200, $w->files->firstWhere('type', 'watch_screenshot')->sort_order);
        $this->assertSame(300, $w->files->firstWhere('type', 'aod_screenshot')->sort_order);
        $this->assertSame(100, $w->files->firstWhere('type', 'push_notification')->sort_order);
        $this->rpc('import_watchface', ['request_key' => 'again'] + $a)->assertJsonPath('result.isError', true);
        $this->assertDatabaseCount('watchfaces', 1);
    }

    public function test_separate_attachments_and_append(): void
    {
        $this->connect();
        $sample = $this->sampleFiles();
        $this->app->instance(Attachment::class, new class(array_values($sample)) extends Attachment
        {
            public function __construct(private array $sample) {}

            public function download(string $url, string $path, int $limit, int $seconds): void
            {
                file_put_contents($path, $this->sample[(int) basename($url)]);
            }
        });
        $files = array_map(fn ($i) => ['file_id' => "id-$i", 'download_url' => "https://files.oaiusercontent.com/$i"], range(0, 4));
        $args = $this->listing() + ['package_name' => 'org.example.mcpcheck', 'files' => $files, 'roles' => ['apk', 'icon', 'promo', 'promo', 'watch_screenshot']];
        $job = $this->tool('import_watchface', $args);
        $status = $this->tool('upload_status', $job);
        $this->assertSame('attached', $status['state'], $status['error'] ?? '');
        $this->assertSame(['animated_icon', 'aod_screenshot', 'push_notification'], $status['missing_optional']);
        $append = ['id' => $status['id'], 'kind' => 'screenshot', 'files' => [$files[2]], 'request_key' => 'extra'];
        $job = $this->tool('upload_files', $append);
        $this->assertSame(3, $this->tool('upload_status', $job)['files']['screenshot']);
        $this->rpc('upload_files', ['files' => array_fill(0, 7, $files[2]), 'request_key' => 'overflow'] + $append)->assertJsonPath('result.isError', true);
    }

    private function review(): \App\Models\WatchfaceRating
    {
        $this->connect();
        $id = $this->draft()['id'];
        Watchface::whereKey($id)->update(['status' => 'published']);

        return \App\Models\WatchfaceRating::create(['watchface_id' => $id, 'user_id' => User::factory()->create()->id,
            'rating' => 2, 'comment' => 'Question about the date']);
    }

    private function reviewTarget($review): array
    {
        $data = $this->tool('list_reviews', ['review_id' => $review->id]);
        $this->assertSame(1, $data['total']);
        $this->assertArrayNotHasKey('user', $data['items'][0]);
        $this->assertArrayNotHasKey('user_id', $data['items'][0]);

        return array_intersect_key($data['items'][0], array_flip(['review_id', 'watchface_id', 'revision']));
    }

    public function test_review_scopes_and_ownership(): void
    {
        $r = $this->review();
        $this->rpc('list_reviews')->assertForbidden();
        $this->rpc('reply_to_review')->assertForbidden();
        $this->connect('reviews.read');
        $this->rpc('statistics')->assertForbidden();
        $a = $this->reviewTarget($r);
        $this->rpc('reply_to_review', $a + ['reply' => 'Hello'])->assertForbidden();
        $this->rpc('delete_review_reply', $a)->assertForbidden();
        $this->rpc('report_review', $a + ['reason' => 'Reported for review'])->assertForbidden();
        $this->connect('reviews.read reviews.write');
        $other = Watchface::findOrFail($r->watchface_id)->replicate();
        $other->slug = 'different-slug';
        $other->save();
        $this->rpc('reply_to_review', ['watchface_id' => $other->id, 'reply' => 'Wrong'] + $a)->assertJsonPath('result.isError', true);
        Watchface::whereKey($r->watchface_id)->update(['developer_id' => User::factory()->create()->id]);
        $this->assertSame(0, $this->tool('list_reviews')['total']);
        $this->rpc('reply_to_review', $a + ['reply' => 'Hello'])->assertJsonPath('result.isError', true);
        $this->rpc('report_review', $a + ['reason' => 'Reported for review'])->assertJsonPath('result.isError', true);
        $this->assertDatabaseCount('watchface_rating_replies', 0);
        $this->assertDatabaseCount('watchface_rating_complaints', 0);
    }

    public function test_review_reply_update_delete_and_filters(): void
    {
        $r = $this->review();
        $this->mock(\App\Services\NotificationService::class, fn ($m) => $m->shouldReceive('notifyUserReviewReply')->twice());
        $this->connect('reviews.read reviews.write');
        $summary = $this->tool('list_reviews', ['rating' => 2, 'unanswered' => true, 'search' => 'date', 'summary_only' => true]);
        $this->assertEquals(2, $summary['average']);
        $this->assertEquals(1, $summary['stars'][2]);
        $this->assertArrayNotHasKey('items', $summary);
        $a = $this->reviewTarget($r);
        $posted = $this->tool('reply_to_review', $a + ['reply' => 'First']);
        $this->assertNotNull($posted['reply_id']);
        $this->assertSame(0, $this->tool('list_reviews', ['unanswered' => true])['total']);
        $this->rpc('reply_to_review', $a + ['reply' => 'Stale'])->assertJsonPath('result.isError', true);
        $a = $this->reviewTarget($r);
        $this->rpc('reply_to_review', $a + ['reply' => 'First'])->assertJsonPath('result.isError', true);
        $updated = $this->tool('reply_to_review', $a + ['reply' => 'Updated']);
        $this->assertSame($posted['reply_id'], $updated['reply_id']);
        $this->assertSame('Updated', $r->fresh()->reply->reply);
        $this->rpc('delete_review_reply', $a)->assertJsonPath('result.isError', true);
        $deleted = $this->tool('delete_review_reply', $this->reviewTarget($r));
        $this->assertNull($deleted['reply_id']);
        $this->assertNull($r->fresh()->reply);
        $this->assertSame('Question about the date', $r->fresh()->comment);
    }

    public function test_review_complaint_is_submitted_once_and_tracked(): void
    {
        $r = $this->review();
        foreach ([\App\Services\SalesMaxBot::class, \App\Services\TelegramBotService::class] as $service) {
            $this->mock($service, fn ($m) => $m->shouldReceive('notifyReviewComplaint')->once());
        }
        $this->connect('reviews.read reviews.write');
        $a = $this->reviewTarget($r);
        $this->rpc('report_review', $a + ['reason' => 'short'])->assertJsonPath('result.isError', true);
        $sent = $this->tool('report_review', $a + ['reason' => 'Test complaint containing details']);
        $this->assertSame('pending', $sent['report_status']);
        $this->rpc('report_review', $this->reviewTarget($r) + ['reason' => 'Another test complaint'])->assertJsonPath('result.isError', true);
        $this->assertDatabaseCount('watchface_rating_complaints', 1);
        $reports = $this->tool('list_review_reports', ['status' => 'pending']);
        $this->assertSame($r->id, $reports['items'][0]['rating_id']);
        $this->assertArrayNotHasKey('review_user_name', $reports['items'][0]);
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
