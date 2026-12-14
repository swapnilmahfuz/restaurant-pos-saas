<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Uploaded pictures (food photos, restaurant logo). The upload is decoded and written again as a small JPEG, so whatever
 * the file contained (metadata, scripts, odd formats) never reaches the disk. Files live on the private disk and are served
 * only through routes that check who is asking.
 */
final class Images
{
    public const RULES = ['file', 'mimes:jpg,jpeg,png,webp', 'max:3072'];

    /** @return string path on the private disk */
    public static function store(UploadedFile $file, int $restaurant, string $kind, int $edge): string
    {
        $source = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
        abort_unless($source !== false, 422, 'That picture could not be read. Use a JPG, PNG or WebP file.');
        [$width, $height] = [imagesx($source), imagesy($source)];
        abort_if($width < 1 || $height < 1 || $width * $height > 36_000_000, 422, 'That picture is too large.');
        $scale = min(1, $edge / max($width, $height));
        $target = imagecreatetruecolor(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
        imagefill($target, 0, 0, imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $source, 0, 0, 0, 0, imagesx($target), imagesy($target), $width, $height);
        ob_start();
        imagejpeg($target, null, 85);
        $bytes = (string) ob_get_clean();
        $path = 'media/'.$restaurant.'/'.$kind.'-'.Str::random(24).'.jpg';
        Storage::disk('local')->put($path, $bytes);

        return $path;
    }

    public static function forget(?string $path): void
    {
        if ($path !== null && str_starts_with($path, 'media/')) {
            Storage::disk('local')->delete($path);
        }
    }

    public static function response(?string $path)
    {
        abort_if($path === null || ! Storage::disk('local')->exists($path), 404);

        return response(Storage::disk('local')->get($path), 200, ['Content-Type' => 'image/jpeg', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Where the file sits on disk, for the PDF receipt. */
    public static function file(?string $path): ?string
    {
        return $path !== null && Storage::disk('local')->exists($path) ? Storage::disk('local')->path($path) : null;
    }
}
