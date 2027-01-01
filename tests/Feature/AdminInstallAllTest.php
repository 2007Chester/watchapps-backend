<?php

namespace Tests\Feature;

use App\Models\Upload;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfaceFile;
use App\Models\WatchfaceFileNormalization;
use App\Models\WatchfaceSale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminInstallAllTest extends TestCase
{
    use RefreshDatabase;

    private const SETTING = '/api/admin/install-all';

    private function admin(): User
    {
        $user = User::factory()->create();
        UserRole::create(['user_id' => $user->id, 'role' => 'admin']);

        return $user;
    }

    private function face(User $author, bool $free = false): Watchface
    {
        $face = Watchface::create([
            'developer_id' => $author->id,
            'title' => 'Test face',
            'slug' => 'test-'.uniqid(),
            'price' => $free ? 0 : 99,
            'is_free' => $free,
            'status' => 'published',
        ]);
        $filename = $face->slug.'.apk';
        Storage::disk('public')->put('uploads/'.$filename, 'test package');
        $upload = Upload::create([
            'user_id' => $author->id,
            'filename' => $filename,
            'original_name' => $filename,
            'mime' => 'application/vnd.android.package-archive',
            'size' => 12,
        ]);
        WatchfaceFile::create([
            'watchface_id' => $face->id,
            'upload_id' => $upload->id,
            'type' => 'apk',
            'version_code' => 1,
            'version' => '1.0',
        ]);

        return $face;
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    private function install(Watchface $face): string
    {
        return $this->postJson('/api/device/install-request', [
            'device_type' => 'wear',
            'slug' => $face->slug,
        ])->assertOk()->assertJsonStructure(['download_url', 'install_id'])->json('install_id');
    }

    private function assertNoHistory(): void
    {
        $this->assertDatabaseCount('watchface_sales', 0);
        $this->assertDatabaseCount('watchface_downloads', 0);
        $this->assertDatabaseCount('watchface_installations', 0);
        foreach (['my/purchases', 'device/purchases', 'my/installations'] as $path) {
            $this->getJson('/api/'.$path)->assertOk()->assertExactJson([]);
        }
    }

    public function test_setting_is_personal_and_requires_current_admin_role(): void
    {
        $admin = $this->admin();
        $other = $this->admin();
        $face = $this->face(User::factory()->create());
        $this->getJson(self::SETTING)->assertUnauthorized();
        Sanctum::actingAs($admin);
        $this->getJson(self::SETTING)->assertJsonPath('enabled', false);
        $this->putJson(self::SETTING, ['enabled' => 'yes'])->assertUnprocessable();
        $this->putJson(self::SETTING, ['enabled' => true, 'user_id' => $other->id])->assertOk()->assertJsonPath('enabled', true);
        $this->getJson(self::SETTING)->assertJsonPath('enabled', true);
        Sanctum::actingAs($other);
        $this->getJson(self::SETTING)->assertJsonPath('enabled', false);
        $this->getJson("/api/watchfaces/{$face->id}/purchased")->assertJsonPath('purchased', false);
        $admin->roles()->where('role', 'admin')->delete();
        Sanctum::actingAs($admin);
        $this->getJson(self::SETTING)->assertForbidden();
        $this->putJson(self::SETTING, ['enabled' => true])->assertForbidden();
        $this->getJson("/api/watchfaces/{$face->id}/purchased")->assertJsonPath('purchased', false);
        $this->getJson("/api/watchfaces/{$face->id}/apk")->assertForbidden();
    }

    public function test_off_allows_own_work_but_requires_payment_for_other_paid_faces(): void
    {
        $admin = $this->admin();
        $own = $this->face($admin);
        $other = $this->face(User::factory()->create());
        Sanctum::actingAs($admin);
        $this->getJson("/api/watchfaces/{$own->id}/purchased")->assertJsonPath('purchased', true);
        $this->postJson('/api/purchase', ['watchface_id' => $own->id])->assertOk()->assertJsonPath('complimentary_access', true);
        $this->getJson("/api/watchfaces/{$own->id}/apk")->assertOk();
        $id = $this->install($own);
        $this->postJson('/api/device/install-status', ['install_id' => $id, 'status' => 'installed', 'watchface_id' => $own->id])->assertOk();
        $this->getJson("/api/watchfaces/{$other->id}/purchased")->assertJsonPath('purchased', false);
        $this->getJson("/api/watchfaces/{$other->id}/package-link")->assertForbidden();
        $this->getJson("/api/watchfaces/{$other->id}/apk")->assertForbidden();
        $this->postJson('/api/device/install-request', ['device_type' => 'phone', 'watchface_id' => $other->id])
            ->assertForbidden()->assertJsonPath('error', 'not_purchased');
        $this->assertNoHistory();
    }

    public function test_installs_in_test_mode_never_create_sales_or_statistics_even_after_switching_off(): void
    {
        $admin = $this->admin();
        $author = User::factory()->create();
        $paid = $this->face($author);
        $free = $this->face($author, true);
        Sanctum::actingAs($admin);
        $this->putJson(self::SETTING, ['enabled' => true])->assertOk();
        $ids = [];
        foreach ([$paid, $free] as $face) {
            $this->getJson("/api/watchfaces/{$face->id}/purchased")->assertJsonPath('purchased', true)->assertJsonPath('complimentary_access', true);
            $this->postJson('/api/purchase', ['watchface_id' => $face->id, 'use_bonus_points' => true])
                ->assertOk()->assertJsonPath('complimentary_access', true)->assertJsonMissingPath('sale_id');
            $this->getJson("/api/watchfaces/{$face->id}/apk")->assertOk();
            $this->getJson("/api/watchfaces/{$face->id}/package-link")->assertOk();
            $this->postJson("/api/watchface/{$face->id}/log/view")->assertJsonPath('skipped', true);
            $this->postJson("/api/watchface/{$face->id}/log/click")->assertJsonPath('skipped', true);
            $this->postJson('/api/track/transition', ['target_type' => 'watchface', 'target_id' => $face->id, 'event' => 'open'])
                ->assertJsonPath('skipped', true);
            $ids[$face->id] = $this->install($face);
        }
        $this->assertNoHistory();
        $this->putJson(self::SETTING, ['enabled' => false])->assertJsonPath('enabled', false);
        foreach ($ids as $faceId => $id) {
            $this->getJson("/api/device/install-status/$id")->assertJsonPath('status', 'requested');
            foreach (['installing', 'installed', 'installed'] as $status) {
                $this->postJson('/api/device/install-status', ['install_id' => $id, 'status' => $status, 'watchface_id' => $faceId])->assertOk();
                $this->getJson("/api/device/install-status/$id")->assertJsonPath('status', $status);
            }
        }
        $this->getJson("/api/watchfaces/{$paid->id}/purchased")->assertJsonPath('purchased', false);
        $this->getJson("/api/watchfaces/{$paid->id}/apk")->assertForbidden();
        Sanctum::actingAs($author);
        $this->getJson("/api/device/install-status/$id")->assertJsonPath('found', false);
        $this->postJson('/api/device/install-status', ['install_id' => $id, 'status' => 'installed'])->assertNotFound();
        Sanctum::actingAs($admin);
        $this->travel(2)->hours();
        $this->getJson("/api/device/install-status/$id")->assertJsonPath('found', false);
        $this->postJson('/api/device/install-status', ['install_id' => $id, 'status' => 'installed', 'watchface_id' => $free->id])->assertNotFound();
        $this->assertNoHistory();
    }

    public function test_android_can_request_a_normalized_wff_without_buying_it(): void
    {
        $client = 'com.watchapps.app';
        config(['wff.client_package' => $client, 'wff.repackage.enabled' => false]);
        $face = $this->face(User::factory()->create());
        $file = WatchfaceFile::sole();
        $file->update(['type' => 'wff']);
        WatchfaceFileNormalization::create([
            'watchface_file_id' => $file->id,
            'client_package' => $client,
            'normalized_from_upload_id' => $file->upload_id,
            'normalized_upload_id' => $file->upload_id,
            'file_hash_sha256' => hash('sha256', 'test package'),
            'validation_status' => 'valid',
            'validation_token' => 'fixture-validation',
        ]);
        Sanctum::actingAs($this->admin());
        $this->putJson(self::SETTING, ['enabled' => true])->assertOk();
        $id = $this->withHeader('X-Client-Package', $client)->postJson('/api/device/install-request', [
            'device_type' => 'phone',
            'watchface_id' => $face->id,
            'device_sdk' => 36,
        ])->assertOk()->assertJsonPath('package_type', 'wff')->assertJsonPath('validation_token', 'fixture-validation')->json('install_id');
        $this->postJson('/api/device/install-status', ['install_id' => $id, 'status' => 'installed'])->assertOk();
        $this->getJson("/api/device/install-status/$id")->assertJsonPath('status', 'installed');
        $this->assertNoHistory();
    }

    public function test_normal_installs_and_existing_purchases_are_preserved(): void
    {
        $admin = $this->admin();
        $face = $this->face(User::factory()->create(), true);
        Sanctum::actingAs($admin);
        $normalId = $this->install($face);
        $this->postJson('/api/device/install-status', ['install_id' => $normalId, 'status' => 'installed'])->assertOk();
        $this->getJson('/api/my/purchases')->assertOk()->assertJsonCount(1);
        $sale = WatchfaceSale::sole();
        $this->putJson(self::SETTING, ['enabled' => true])->assertOk();
        $this->install($face);
        $this->putJson(self::SETTING, ['enabled' => false])->assertOk();
        $this->assertSame($sale->id, WatchfaceSale::sole()->id);
        $this->assertDatabaseCount('watchface_installations', 1);
        $this->getJson('/api/my/purchases')->assertOk()->assertJsonCount(1);
    }
}
