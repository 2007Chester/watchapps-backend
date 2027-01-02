<?php

namespace App\Mcp;

use Illuminate\Http\UploadedFile;
use Symfony\Component\Process\Process;
use ZipArchive;

class Attachment
{
    public static function host(string $url): string
    {
        Problem::check(strlen($url) <= 8192 && ! preg_match('/[\x00-\x20\x7f\\\\#]/', $url)
            && preg_match('~\Ahttps://((?:[a-z0-9-]+\.)+oaiusercontent\.com|(?:files|api)\.openai\.com|chatgpt\.com|(?:cdn|files)\.oaistatic\.com)/~D', $url, $m) === 1,
            'Use a fresh ChatGPT attachment. Unsupported file host.');

        return $m[1];
    }

    public function download(string $url, string $path, int $limit, int $seconds): void
    {
        $host = self::host($url);
        $ip = gethostbyname($host);
        Problem::check((bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE), 'File host unavailable.');
        $out = fopen($path, 'wb');
        $ch = curl_init($url);
        try {
            curl_setopt_array($ch, [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROXY => '', CURLOPT_RESOLVE => ["$host:443:$ip"], CURLOPT_TIMEOUT => $seconds, CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_MAXFILESIZE => $limit, CURLOPT_WRITEFUNCTION => static function ($ch, $chunk) use ($out, &$limit) {
                    $limit -= strlen($chunk);

                    return $limit < 0 ? 0 : fwrite($out, $chunk);
                }]);
            Problem::check(curl_exec($ch) && curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200 && ftell($out) > 0,
                'Download failed or size limit exceeded. Reattach the file and use a new request key.');
        } finally {
            fclose($out);
            curl_close($ch);
        }
    }

    public function verify(string $path, string $kind, ?string $package): UploadedFile
    {
        $ext = 'apk';
        if ($kind === 'apk') {
            $this->apk($path, $package);
        } else {
            $info = @getimagesize($path);
            $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
            Problem::check($ext && $info[0] <= 4096 && $info[1] <= 4096 && $info[0] * $info[1] <= 10000000, 'Invalid image or excessive dimensions.');
            if ($kind === 'screenshot') {
                Problem::check(in_array($ext, ['jpg', 'png'], true), 'Promo must be PNG or JPG.');
            }
            if ($kind === 'icon') {
                Problem::check($info[0] === 512 && $info[1] === 512, 'Use a 512x512 PNG, JPG or WebP icon.');
            }
            if (in_array($kind, ['watch_screenshot', 'aod_screenshot'], true)) {
                Problem::check(in_array($ext, ['png', 'jpg'], true) && $info[0] === 450 && $info[1] === 450, 'Use a 450x450 PNG or JPG.');
            }
            if ($kind !== 'animated_icon') {
                $image = @imagecreatefromstring(file_get_contents($path));
                Problem::check((bool) $image, 'Image decoding failed.');
                imagedestroy($image);
            }
        }

        // Never use client-controlled filenames on disk.
        return new UploadedFile($path, bin2hex(random_bytes(16)).'.'.$ext, null, null, true);
    }

    private function apk(string $path, string $package): void
    {
        $zip = new ZipArchive;
        Problem::check($zip->open($path) === true && $zip->numFiles <= 4096 && $zip->locateName('AndroidManifest.xml') !== false
            && $zip->locateName('res/raw/watchface.xml') !== false, 'Expected a Wear OS Watch Face Format APK.');
        $size = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->statIndex($i);
            $size += $entry['size'];
            Problem::check($size <= 160 * 1024 * 1024 && $entry['size'] <= 32 * 1024 * 1024 &&
                ! preg_match('~(^/|\\\\|(?:^|/)\.\.(?:/|$)|\.(dex|so)$)~i', $entry['name']), 'Unsafe or oversized APK.');
        }
        $zip->close();
        $signer = config('wff.repackage.apksigner_path') ?: '/usr/lib/android-sdk/build-tools/36.0.0/apksigner';
        $verify = new Process([$signer, 'verify', '--print-certs', $path]);
        $verify->setTimeout(12)->run();
        Problem::check($verify->isSuccessful() && ! str_contains($verify->getOutput(), 'CN=Android Debug'), 'Release signature required.');
        $aapt = new Process(['/usr/bin/aapt', 'dump', 'badging', $path]);
        $aapt->setTimeout(8)->run();
        Problem::check($aapt->isSuccessful() && str_starts_with($aapt->getOutput(), "package: name='$package' ")
            && ! str_contains($aapt->getOutput(), 'application-debuggable'), 'Unexpected package name or debug APK.');
    }
}
