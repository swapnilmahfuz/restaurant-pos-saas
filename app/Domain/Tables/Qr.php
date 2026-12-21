<?php

namespace App\Domain\Tables;

use BaconQrCode\Renderer\GDLibRenderer;
use BaconQrCode\Writer;

/** QR images and printable PDFs. Only the random token URL is encoded: no restaurant, branch or table ids. */
final class Qr
{
    public static function png(string $url, int $size = 480): string
    {
        return (new Writer(new GDLibRenderer($size, 2)))->writeString($url);
    }

    /**
     * Framed table cards: four per A4 page, or one large card on A5 when a single table is printed.
     *
     * @param  iterable<object>  $tables  rows with code, section and public_token (already scoped to one branch)
     * @param  ?string  $logo  file on disk of the uploaded restaurant logo; without one the header shows the name only
     */
    public static function pdf(string $restaurant, string $branch, iterable $tables, ?string $logo = null, bool $single = false): string
    {
        $pdf = new QrCardPdf('P', 'mm', $single ? 'A5' : 'A4');
        $pdf->SetAutoPageBreak(false);
        $pdf->SetTitle('Table QR cards', true);
        $count = 0;
        foreach ($tables as $table) {
            if ($table->public_token === null) {
                continue;
            }
            $count++;
            if ($single) {
                $pdf->AddPage();
                self::card($pdf, 4, 7, 1.4, $restaurant, $branch, $table, $logo);

                break;
            }
            $slot = ($count - 1) % 4;
            if ($slot === 0) {
                $pdf->AddPage();
            }
            self::card($pdf, 5 + ($slot % 2) * 100, 8.5 + intdiv($slot, 2) * 140, 1.0, $restaurant, $branch, $table, $logo);
        }
        if ($count === 0) {
            $pdf->AddPage();
            $pdf->SetFont('Helvetica', '', 12);
            $pdf->Cell(0, 10, 'No active QR codes.');
        }

        return $pdf->Output('S');
    }

    /** One card on a 100 x 140 mm cell at ($x, $y), every size multiplied by $k. */
    private static function card(QrCardPdf $pdf, float $x, float $y, float $k, string $restaurant, string $branch, object $table, ?string $logo): void
    {
        $rose = [217, 54, 70];
        $soft = [255, 241, 240];
        $ink = [37, 37, 37];
        $grey = [117, 117, 117];
        $cx = $x + 50 * $k;
        // thick rounded colour frame, then the white face
        $pdf->roundRect($x + 2.5 * $k, $y + 2.5 * $k, 95 * $k, 135 * $k, 6 * $k, $rose, null);
        $pdf->roundRect($x + 5.5 * $k, $y + 5.5 * $k, 89 * $k, 129 * $k, 4 * $k, [255, 255, 255], null);
        // header band: logo (only if one was uploaded) and the names
        $pdf->roundRect($x + 8 * $k, $y + 8 * $k, 84 * $k, 15 * $k, 3 * $k, $soft, null);
        $textX = $x + 8 * $k;
        $textW = 84 * $k;
        $align = 'C';
        if ($logo !== null) {
            $pdf->Image($logo, $x + 10 * $k, $y + 10 * $k, 11 * $k, 11 * $k, 'JPG');
            $textX = $x + 24 * $k;
            $textW = 66 * $k;
            $align = 'L';
        }
        $pdf->SetTextColor(...$ink);
        $pdf->fitText($textX, $y + 9.5 * $k, $textW, 7 * $k, self::text($restaurant), 'B', 13 * $k, 8 * $k, $align);
        $pdf->SetTextColor(...$grey);
        $pdf->fitText($textX, $y + 16 * $k, $textW, 5 * $k, self::text($branch), '', 9 * $k, 6 * $k, $align);
        // TABLE + big number + section
        $pdf->SetTextColor(...$rose);
        $pdf->SetFont('Helvetica', 'B', 8 * $k);
        $pdf->SetXY($x, $y + 26 * $k);
        $pdf->Cell(100 * $k, 4 * $k, 'T  A  B  L  E', 0, 0, 'C');
        $pdf->fitText($x + 10 * $k, $y + 30 * $k, 80 * $k, 14 * $k, self::text((string) $table->code), 'B', 44 * $k, 16 * $k, 'C');
        if (filled($table->section ?? null)) {
            $pdf->SetTextColor(...$grey);
            $pdf->fitText($x + 10 * $k, $y + 45 * $k, 80 * $k, 4 * $k, self::text((string) $table->section), '', 9 * $k, 6 * $k, 'C');
        }
        // QR in a white box with corner brackets
        $box = 50 * $k;
        $bx = $cx - $box / 2;
        $by = $y + 51 * $k;
        $pdf->roundRect($bx, $by, $box, $box, 3 * $k, [255, 255, 255], [234, 220, 218]);
        $file = tempnam(sys_get_temp_dir(), 'qr');
        file_put_contents($file, self::png(Floor::guestUrl($table->public_token)));
        try {
            $pdf->Image($file, $bx + 3.5 * $k, $by + 3.5 * $k, $box - 7 * $k, $box - 7 * $k, 'PNG');
        } finally {
            @unlink($file);
        }
        $pdf->SetDrawColor(...$rose);
        $pdf->SetLineWidth(0.9 * $k);
        $arm = 7 * $k;
        foreach ([[$bx, $by, 1, 1], [$bx + $box, $by, -1, 1], [$bx, $by + $box, 1, -1], [$bx + $box, $by + $box, -1, -1]] as [$px, $py, $dx, $dy]) {
            $pdf->Line($px, $py, $px + $dx * $arm, $py);
            $pdf->Line($px, $py, $px, $py + $dy * $arm);
        }
        // ribbon
        $ry = $y + 106 * $k;
        $pdf->SetFillColor(...$rose);
        $pdf->Rect($x + 5.5 * $k, $ry, 89 * $k, 11 * $k, 'F');
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Helvetica', 'B', 14 * $k);
        $pdf->SetXY($x, $ry + 2.4 * $k);
        $pdf->Cell(100 * $k, 6 * $k, 'SCAN NOW TO ORDER', 0, 0, 'C');
        // three steps
        $labels = ['Scan', 'Choose', 'Place order'];
        foreach ($labels as $i => $label) {
            $sx = $x + [14, 40, 64][$i] * $k;
            $pdf->SetFillColor(...$soft);
            $pdf->Circle($sx, $y + 122 * $k, 3 * $k, 'F');
            $pdf->SetTextColor(...$rose);
            $pdf->SetFont('Helvetica', 'B', 8 * $k);
            $pdf->SetXY($sx - 3 * $k, $y + 120.2 * $k);
            $pdf->Cell(6 * $k, 3.6 * $k, (string) ($i + 1), 0, 0, 'C');
            $pdf->SetTextColor(...$ink);
            $pdf->SetFont('Helvetica', '', 8 * $k);
            $pdf->SetXY($sx + 3.5 * $k, $y + 120.2 * $k);
            $pdf->Cell(20 * $k, 3.6 * $k, $label, 0, 0, 'L');
        }
        $pdf->SetTextColor(...$grey);
        $pdf->SetFont('Helvetica', '', 7.5 * $k);
        $pdf->SetXY($x, $y + 126 * $k);
        $pdf->Cell(100 * $k, 3.5 * $k, 'No app needed. Just point your phone camera.', 0, 0, 'C');
        $pdf->SetFont('Helvetica', '', 6.5 * $k);
        $pdf->SetXY($x, $y + 129.8 * $k);
        $pdf->Cell(100 * $k, 3 * $k, 'Software provider: '.self::provider(), 0, 0, 'C', false, (string) config('landing.provider_url'));
    }

    public static function provider(): string
    {
        return (string) parse_url((string) config('landing.provider_url'), PHP_URL_HOST);
    }

    private static function text(string $value): string
    {
        // FPDF core fonts are Latin-1 only.
        return mb_convert_encoding(mb_substr($value, 0, 40), 'ISO-8859-1', 'UTF-8');
    }
}
