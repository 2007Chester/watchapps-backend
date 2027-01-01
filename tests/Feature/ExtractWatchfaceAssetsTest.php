<?php

namespace Tests\Feature;

use App\Models\Upload;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ExtractWatchfaceAssetsTest extends TestCase
{
    use RefreshDatabase;

    public function test_extracts_icon_but_never_uses_an_aod_layer_as_a_screenshot(): void
    {
        Storage::fake('public');

        $developer = User::factory()->create();
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);
        Sanctum::actingAs($developer);

        $packageBinary = $this->buildTestPackageZip();
        $filename = 'test_watchface_package.apk';
        Storage::disk('public')->put('uploads/'.$filename, $packageBinary);

        $upload = Upload::create([
            'user_id' => $developer->id,
            'filename' => $filename,
            'original_name' => 'face.apk',
            'mime' => 'application/vnd.android.package-archive',
            'size' => strlen($packageBinary),
        ]);

        $response = $this->postJson('/api/upload/extract-watchface-assets', [
            'upload_id' => $upload->id,
        ]);

        $response->assertOk()->assertJsonPath('success', true);
        $this->assertIsInt($response->json('icon.upload_id'));
        $this->assertNotEmpty($response->json('icon.url'));
        $this->assertNull($response->json('aod'));
    }

    public function test_ambient_scene_is_rendered_and_respects_opt_out(): void
    {
        if (! is_file((string) config('wff_preview.renderer'))) {
            $this->markTestSkipped('Requires installed WFF renderer');
        }
        Storage::fake('public');
        $developer = User::factory()->create();
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);
        Sanctum::actingAs($developer);
        $disk = Storage::disk('public');
        $disk->put('uploads/test.apk', $this->buildTestPackageZip());
        $path = $disk->path('uploads/test.apk');
        $zip = new \ZipArchive;
        $zip->open($path);
        $zip->addFromString('AndroidManifest.xml', 'fixture');
        $zip->addFromString('resources.arsc', 'fixture');
        $zip->addFromString('res/raw/watchface.xml', '<WatchFace width="450" height="450"><Scene>'
            .'<PartImage width="450" height="450"><Variant mode="AMBIENT" target="alpha" value="0"/>'
            .'<Image resource="preview"/></PartImage><DigitalClock width="450" height="450">'
            .'<TimeText format="hh:mm" width="450" height="450"><Font family="SYNC_TO_DEVICE" size="64"/>'
            .'</TimeText></DigitalClock></Scene></WatchFace>');
        $zip->close();
        $upload = Upload::create(['user_id' => $developer->id, 'filename' => 'test.apk',
            'original_name' => 'face.apk', 'mime' => 'application/vnd.android.package-archive', 'size' => filesize($path)]);
        $url = '/api/upload/extract-watchface-assets';
        $this->postJson($url, ['upload_id' => $upload->id, 'extract_aod' => false])->assertOk()->assertJsonPath('aod', null);
        $response = $this->postJson($url, ['upload_id' => $upload->id])->assertOk()->assertJsonPath('aod.source', 'WFF_AMBIENT');
        $aod = Upload::findOrFail($response->json('aod.upload_id'));
        $this->assertEquals($developer->id, $aod->user_id);
        $image = imagecreatefrompng($disk->path('uploads/'.$aod->filename));
        $this->assertSame([450, 450], [imagesx($image), imagesy($image)]);
        $this->assertSame(0, imagecolorat($image, 10, 10));
        Sanctum::actingAs(User::factory()->create());
        $this->postJson($url, ['upload_id' => $upload->id])->assertForbidden();
    }

    public function test_skips_tiny_aod_no_placeholder(): void
    {
        Storage::fake('public');

        $developer = User::factory()->create();
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);
        Sanctum::actingAs($developer);

        $packageBinary = $this->buildTestPackageZip(includeRealAod: false, includeAodNo: true);
        $filename = 'test_watchface_aod_no.apk';
        Storage::disk('public')->put('uploads/'.$filename, $packageBinary);

        $upload = Upload::create([
            'user_id' => $developer->id,
            'filename' => $filename,
            'original_name' => 'face.apk',
            'mime' => 'application/vnd.android.package-archive',
            'size' => strlen($packageBinary),
        ]);

        $response = $this->postJson('/api/upload/extract-watchface-assets', [
            'upload_id' => $upload->id,
        ]);

        $response->assertOk()->assertJsonPath('success', true);
        $this->assertIsInt($response->json('icon.upload_id'));
        $this->assertNull($response->json('aod'));
    }

    private function buildTestPackageZip(bool $includeRealAod = true, bool $includeAodNo = false): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'wffpkg');
        $zipPath = $tmp.'.apk';
        @unlink($tmp);

        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($zipPath, \ZipArchive::CREATE) === true);

        $zip->addFromString(
            'res/drawable-nodpi/preview.png',
            $this->makePng(450, 450, [30, 144, 255])
        );

        if ($includeRealAod) {
            $zip->addFromString(
                'res/drawable-nodpi/wfs_aod_demo.png',
                $this->makePng(450, 450, [10, 10, 10])
            );
        }

        if ($includeAodNo) {
            // Крошечная «заглушка» — должна игнорироваться
            $zip->addFromString(
                'res/drawable-nodpi/wfs_aod_no_stub.png',
                $this->makePng(8, 8, [0, 0, 0])
            );
        }

        $zip->close();
        $binary = file_get_contents($zipPath);
        @unlink($zipPath);

        return $binary === false ? '' : $binary;
    }

    private function makePng(int $w, int $h, array $rgb): string
    {
        $im = imagecreatetruecolor($w, $h);
        $color = imagecolorallocate($im, $rgb[0], $rgb[1], $rgb[2]);
        imagefilledrectangle($im, 0, 0, $w, $h, $color);
        // Шум, чтобы PNG не схлопывался до пары килобайт (как у реальных скринов)
        for ($i = 0; $i < 800; $i++) {
            $c = imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255));
            imagesetpixel($im, random_int(0, $w - 1), random_int(0, $h - 1), $c);
        }
        ob_start();
        imagepng($im);
        $data = ob_get_clean();
        imagedestroy($im);

        return $data === false ? '' : $data;
    }
}
