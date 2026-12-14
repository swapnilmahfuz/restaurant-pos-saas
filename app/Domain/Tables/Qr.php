<?php

namespace App\Domain\Tables;

use BaconQrCode\Renderer\GDLibRenderer;
use BaconQrCode\Writer;
use FPDF;

/** QR images and printable PDFs. Only the random token URL is encoded: no restaurant, branch or table ids. */
final class Qr
{
    public static function png(string $url, int $size = 480): string
    {
        return (new Writer(new GDLibRenderer($size, 2)))->writeString($url);
    }

    /**
     * @param  iterable<object>  $tables  rows with code, type, section and public_token (already scoped to one branch)
     */
    public static function pdf(string $restaurant, string $branch, iterable $tables): string
    {
        $pdf = new FPDF('P', 'mm', 'A4');
        $pdf->SetAutoPageBreak(false);
        $pdf->SetTitle('Table QR codes', true);
        $count = 0;
        foreach ($tables as $table) {
            if ($table->public_token === null) {
                continue;
            }
            $count++;
            $slot = ($count - 1) % 4;
            if ($slot === 0) {
                $pdf->AddPage();
            }
            $x = 10 + ($slot % 2) * 100;
            $y = 10 + intdiv($slot, 2) * 140;
            $file = tempnam(sys_get_temp_dir(), 'qr');
            file_put_contents($file, self::png(Floor::guestUrl($table->public_token)));
            try {
                $pdf->Image($file, $x + 10, $y + 30, 80, 80, 'PNG');
            } finally {
                @unlink($file);
            }
            $pdf->SetFont('Helvetica', 'B', 16);
            $pdf->SetXY($x, $y + 5);
            $pdf->Cell(100, 8, self::text($restaurant), 0, 2, 'C');
            $pdf->SetFont('Helvetica', '', 12);
            $pdf->Cell(100, 7, self::text($branch), 0, 2, 'C');
            $pdf->SetFont('Helvetica', 'B', 22);
            $pdf->SetXY($x, $y + 112);
            $pdf->Cell(100, 12, self::text('Table '.$table->code), 0, 2, 'C');
            $pdf->SetFont('Helvetica', '', 10);
            $pdf->Cell(100, 6, 'Scan to see the menu and send your order', 0, 0, 'C');
        }
        if ($count === 0) {
            $pdf->AddPage();
            $pdf->SetFont('Helvetica', '', 12);
            $pdf->Cell(0, 10, 'No active QR codes.');
        }

        return $pdf->Output('S');
    }

    private static function text(string $value): string
    {
        // FPDF core fonts are Latin-1 only.
        return mb_convert_encoding(mb_substr($value, 0, 40), 'ISO-8859-1', 'UTF-8');
    }
}
