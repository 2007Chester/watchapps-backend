<?php

namespace Tests\Unit;

use App\Http\Controllers\UploadController;
use App\Models\User;
use App\Services\ConstructorIconNormalizer;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Feature RefreshDatabase ломается на MySQL-only миграциях; здесь — минимальная схема uploads.
 */
class ConstructorIconUploadNormalizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('uploads');
        Schema::create('uploads', function (Blueprint $table) {
            $table->id();
            $table->string('filename');
            $table->string('thumbnail_filename')->nullable();
            $table->string('small_thumbnail_filename')->nullable();
            $table->string('optimized_filename')->nullable();
            $table->string('original_name')->nullable();
            $table->string('mime')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('uploads');
        parent::tearDown();
    }

    public function test_store_normalized_icon_writes_transparent_50_png(): void
    {
        $img = imagecreatetruecolor(200, 100);
        $blue = imagecolorallocate($img, 0, 0, 255);
        imagefill($img, 0, 0, $blue);
        $tmp = tempnam(sys_get_temp_dir(), 'ctor_icon_up_');
        $this->assertNotFalse($tmp);
        $pngPath = $tmp.'.png';
        @unlink($tmp);
        imagepng($img, $pngPath);
        imagedestroy($img);

        $file = new UploadedFile($pngPath, 'wide-icon.png', 'image/png', null, true);
        $user = new User;
        $user->id = 1;
        $request = Request::create('/api/upload', 'POST', ['purpose' => 'icon']);
        $request->setUserResolver(static fn () => $user);

        $method = new ReflectionMethod(UploadController::class, 'storeNormalizedIcon');
        $method->setAccessible(true);
        $response = $method->invoke(new UploadController, $request, $file);
        @unlink($pngPath);

        $this->assertSame(200, $response->getStatusCode());
        $payload = $response->getData(true);
        $url = (string) ($payload['url'] ?? '');
        $filename = (string) ($payload['filename'] ?? '');
        $this->assertStringContainsString('ctor_icon_', $filename);
        $this->assertStringEndsWith('.png', $filename);

        $local = storage_path('app/public/uploads/'.$filename);
        $this->assertFileExists($local);

        $out = imagecreatefromstring((string) file_get_contents($local));
        $this->assertNotFalse($out);
        $this->assertSame(ConstructorIconNormalizer::SIZE, imagesx($out));
        $this->assertSame(ConstructorIconNormalizer::SIZE, imagesy($out));
        $corner = imagecolorat($out, 0, 0);
        $this->assertGreaterThanOrEqual(100, ($corner >> 24) & 0x7F);
        imagedestroy($out);

        @unlink($local);
        $this->assertNotSame('', $url);
    }
}
