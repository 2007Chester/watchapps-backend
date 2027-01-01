<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class AnimatedIcon
{
    private const DIR = 'uploads/animated-icons/';

    public static function url(?string $name): ?string
    {
        return $name ? Storage::disk('public')->url(self::DIR.$name) : null;
    }

    public static function store(UploadedFile $file, int $userId): string
    {
        self::check($file->getSize() <= 1048576 && $file->getMimeType() === 'image/webp');
        [$contents] = self::normalize($file->get());
        $name = $userId.'_'.bin2hex(random_bytes(16)).'.webp';
        abort_unless(Storage::disk('public')->put(self::DIR.$name, $contents), 500);

        return $name;
    }

    // Only the uploader may bind a fresh preview. Existing cards need no resubmission.
    public static function validateChange(array $data, int $userId, ?string $currentType = null): void
    {
        if (! isset($data['animated_icon'])) {
            return;
        }

        $name = $data['animated_icon'];
        $disk = Storage::disk('public');
        if (($data['type'] ?? $currentType) !== 'watchface'
            || ! preg_match('/\A'.$userId.'_[a-f0-9]{32}\.webp\z/', $name)
            || ! $disk->exists(self::DIR.$name)
            || $disk->lastModified(self::DIR.$name) < now()->subDays(7)->timestamp) {
            throw ValidationException::withMessages(['animated_icon' => 'Загрузите анимированную иконку заново.']);
        }
    }

    private static function check(bool $valid): void
    {
        if (! $valid) {
            throw ValidationException::withMessages([
                'file' => 'Нужен анимированный WebP. Квадрат 96–512 пикселей, 2–72 кадра от 40 мс, до 6 секунд и 1 МБ.',
            ]);
        }
    }

    private static function uint24(string $bytes, int $offset): int
    {
        return unpack('V', substr($bytes, $offset, 3)."\0")[1];
    }

    private static function chunk(string $tag, string $body): string
    {
        return $tag.pack('V', strlen($body)).$body.(strlen($body) % 2 ? "\0" : '');
    }

    private static function chunks(string $data, int $offset): \Generator
    {
        $length = strlen($data);
        while ($offset < $length) {
            self::check($length - $offset >= 8);
            $size = unpack('V', $data, $offset + 4)[1];
            $end = $offset + 8 + $size;
            self::check($end + ($size % 2) <= $length && ($size % 2 === 0 || $data[$end] === "\0"));
            yield substr($data, $offset, 4) => substr($data, $offset + 8, $size);
            $offset = $end + ($size % 2);
        }
    }

    // GD decodes static WebP. Check dimensions in the actual VP8 bitstream before
    // decoding each bounded subframe, including the optional alpha plane.
    private static function validateFrame(string $frame, int $side): void
    {
        $width = 1 + self::uint24($frame, 6);
        $height = 1 + self::uint24($frame, 9);
        self::check(2 * self::uint24($frame, 0) + $width <= $side
            && 2 * self::uint24($frame, 3) + $height <= $side && ord($frame[15]) < 4);

        $alpha = false;
        $image = false;
        foreach (self::chunks($frame, 16) as $tag => $bits) {
            self::check(! $image && $bits !== '');
            if ($tag === 'ALPH') {
                self::check(! $alpha);
                $alpha = true;

                continue;
            }

            if ($tag === 'VP8 ') {
                self::check(strlen($bits) >= 10 && substr($bits, 3, 3) === "\x9d\x01\x2a");
                $size = unpack('vw/vh', $bits, 6);
                self::check(($size['w'] & 16383) === $width && ($size['h'] & 16383) === $height);
            } else {
                self::check($tag === 'VP8L' && ! $alpha && strlen($bits) >= 5 && $bits[0] === "\x2f");
                $size = unpack('V', $bits, 1)[1];
                self::check(1 + ($size & 16383) === $width && 1 + (($size >> 14) & 16383) === $height);
            }
            $image = true;
        }
        self::check($image);
        $header = $alpha ? self::chunk('VP8X', "\x10\0\0\0".substr($frame, 6, 6)) : '';
        $decoded = @imagecreatefromstring(self::chunk('RIFF', 'WEBP'.$header.substr($frame, 16)));
        self::check($decoded !== false && imagesx($decoded) === $width && imagesy($decoded) === $height);
    }

    // Rebuild an animation-only container. Do not retain EXIF, profiles, arbitrary
    // chunks or appended bytes. Never allocate a full set of coalesced frames.
    /** @return array{string, list<int>} Clean WebP and frame durations in ms */
    public static function normalize(string $data): array
    {
        self::check(strlen($data) >= 44 && strlen($data) <= 1048576 && substr($data, 0, 4) === 'RIFF'
            && unpack('V', $data, 4)[1] === strlen($data) - 8 && substr($data, 8, 4) === 'WEBP');

        $side = $elapsed = 0;
        $delays = [];
        $started = false;
        $result = 'WEBP';
        foreach (self::chunks($data, 12) as $tag => $body) {
            if (! $side) {
                self::check($tag === 'VP8X' && strlen($body) === 10 && (ord($body[0]) & 2) === 2);
                $side = 1 + self::uint24($body, 4);
                self::check($side >= 96 && $side <= 512 && $side === 1 + self::uint24($body, 7));
                $result .= self::chunk('VP8X', chr(ord($body[0]) & 0x12)."\0\0\0".substr($body, 4));
            } elseif (in_array($tag, ['EXIF', 'XMP ', 'ICCP'], true)) {
                continue;
            } elseif ($tag === 'ANIM') {
                self::check(! $started && strlen($body) === 6);
                $started = true;
                $result .= self::chunk('ANIM', substr($body, 0, 4)."\0\0");
            } else {
                self::check($started && $tag === 'ANMF' && strlen($body) >= 24 && count($delays) < 72);
                $ms = self::uint24($body, 12);
                $elapsed += $ms;
                self::check($ms >= 40 && $elapsed <= 6000);
                $delays[] = $ms;
                self::validateFrame($body, $side);
                $result .= self::chunk('ANMF', $body);
            }
        }
        self::check(count($delays) >= 2);

        return [self::chunk('RIFF', $result), $delays];
    }
}
