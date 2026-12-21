<?php

namespace App\Domain\Tables;

/** The same framed table card as the PDF, drawn as a 1000 x 1400 px PNG with GD (10 px per mm). */
final class QrCardImage
{
    private const FONT = __DIR__.'/../../../resources/fonts/';

    public static function available(): bool
    {
        return function_exists('imagettftext') && function_exists('imagecreatetruecolor') && is_file(self::FONT.'DejaVuSans-Bold.ttf');
    }

    public static function render(string $restaurant, string $branch, object $table, string $url, ?string $logo = null): string
    {
        $im = imagecreatetruecolor(1000, 1400);
        imageantialias($im, true);
        $c = fn (int $r, int $g, int $b) => (int) imagecolorallocate($im, $r, $g, $b);
        [$white, $rose, $soft, $ink, $grey, $line] = [$c(255, 255, 255), $c(217, 54, 70), $c(255, 241, 240), $c(37, 37, 37), $c(117, 117, 117), $c(234, 220, 218)];
        imagefill($im, 0, 0, $white);
        self::round($im, 25, 25, 950, 1350, 60, $rose);
        self::round($im, 55, 55, 890, 1290, 40, $white);
        self::round($im, 80, 80, 840, 150, 30, $soft);
        $textX = 80;
        $textW = 840;
        $left = false;
        if ($logo !== null && ($src = @imagecreatefromjpeg($logo))) {
            imagecopyresampled($im, $src, 100, 100, 0, 0, 110, 110, imagesx($src), imagesy($src));
            $textX = 240;
            $textW = 660;
            $left = true;
        }
        self::text($im, $restaurant, true, 46, 30, $textX, $textW, 130, $ink, $left);
        self::text($im, $branch, false, 32, 22, $textX, $textW, 190, $grey, $left);
        self::text($im, 'T  A  B  L  E', true, 28, 28, 0, 1000, 275, $rose, false);
        self::text($im, (string) $table->code, true, 150, 56, 100, 800, 380, $rose, false);
        if (filled($table->section ?? null)) {
            self::text($im, (string) $table->section, false, 32, 22, 100, 800, 470, $grey, false);
        }
        // QR in a white box with corner brackets
        [$bx, $by, $box] = [250, 510, 500];
        self::round($im, $bx, $by, $box, $box, 30, $line);
        self::round($im, $bx + 2, $by + 2, $box - 4, $box - 4, 28, $white);
        $qr = imagecreatefromstring(Qr::png($url, 480));
        imagecopyresampled($im, $qr, $bx + 35, $by + 35, 0, 0, $box - 70, $box - 70, imagesx($qr), imagesy($qr));
        imagesetthickness($im, 9);
        foreach ([[$bx, $by, 1, 1], [$bx + $box, $by, -1, 1], [$bx, $by + $box, 1, -1], [$bx + $box, $by + $box, -1, -1]] as [$x, $y, $dx, $dy]) {
            imageline($im, $x, $y, $x + $dx * 70, $y, $rose);
            imageline($im, $x, $y, $x, $y + $dy * 70, $rose);
        }
        // ribbon and steps
        imagefilledrectangle($im, 55, 1060, 944, 1170, $rose);
        self::text($im, 'SCAN NOW TO ORDER', true, 50, 36, 80, 840, 1115, $white, false);
        foreach (['Scan', 'Choose', 'Place order'] as $i => $label) {
            $sx = [140, 400, 640][$i];
            imagefilledellipse($im, $sx, 1220, 60, 60, $soft);
            self::text($im, (string) ($i + 1), true, 28, 28, $sx - 30, 60, 1220, $rose, false);
            self::text($im, $label, false, 28, 20, $sx + 40, 220, 1220, $ink, true);
        }
        self::text($im, 'No app needed. Just point your phone camera.', false, 26, 18, 80, 840, 1280, $grey, false);
        self::text($im, 'Software provider: '.Qr::provider(), false, 22, 16, 80, 840, 1318, $grey, false);
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    /** One line, vertically centred on $cy, shrinking until it fits $w; left aligned at $x or centred in the box. */
    private static function text($im, string $text, bool $bold, float $size, float $min, int $x, int $w, int $cy, int $color, bool $left): void
    {
        $font = self::FONT.($bold ? 'DejaVuSans-Bold.ttf' : 'DejaVuSans.ttf');
        $text = mb_substr($text, 0, 60);
        do {
            $box = imagettfbbox($size * 0.75, 0, $font, $text);
            $width = $box[2] - $box[0];
            if ($width <= $w || $size <= $min) {
                break;
            }
            $size -= 2;
        } while (true);
        while (mb_strlen($text) > 3 && $width > $w) {
            $text = rtrim(mb_substr(rtrim($text, '.'), 0, -1)).'..';
            $box = imagettfbbox($size * 0.75, 0, $font, $text);
            $width = $box[2] - $box[0];
        }
        $height = $box[1] - $box[7];
        imagettftext($im, $size * 0.75, 0, (int) ($left ? $x : $x + ($w - $width) / 2 - $box[0]), (int) ($cy + $height / 2 - $box[1]), $color, $font, $text);
    }

    private static function round($im, int $x, int $y, int $w, int $h, int $r, int $color): void
    {
        imagefilledrectangle($im, $x + $r, $y, $x + $w - $r, $y + $h, $color);
        imagefilledrectangle($im, $x, $y + $r, $x + $w, $y + $h - $r, $color);
        foreach ([[$x + $r, $y + $r], [$x + $w - $r, $y + $r], [$x + $r, $y + $h - $r], [$x + $w - $r, $y + $h - $r]] as [$cx, $cy]) {
            imagefilledellipse($im, $cx, $cy, $r * 2, $r * 2, $color);
        }
    }
}
