<?php

namespace App\Domain\Payroll;

use App\Domain\Tables\Qr;
use App\Domain\Tables\QrCardPdf;
use App\Support\Images;

/**
 * Staff ID card as a PDF: card size 54 x 86 mm, page one the front (name, picture, role, ID code), page two the back (details and a
 * QR of the ID code only). Made from the employee record each time, so it is always current. Nothing secret is printed: no salary,
 * no NID number.
 */
final class EmployeeIdCard
{
    private const BRAND = [154, 79, 50];

    private const SOFT = [248, 235, 228];

    private const INK = [42, 36, 32];

    private const GREY = [125, 112, 104];

    public static function pdf(string $restaurant, object $employee, ?string $logo = null): string
    {
        $pdf = new QrCardPdf('P', 'mm', [54, 86]);
        $pdf->SetAutoPageBreak(false);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetTitle('ID card '.$employee->code, true);
        self::front($pdf, $restaurant, $employee, $logo);
        self::back($pdf, $restaurant, $employee);

        return $pdf->Output('S');
    }

    private static function ascii(?string $text): string
    {
        return mb_convert_encoding((string) $text, 'ISO-8859-1', 'UTF-8');
    }

    /** Text on one line: shrinks to $min, then is cut so it always fits $w. */
    private static function line(QrCardPdf $pdf, float $x, float $y, float $w, string $text, string $style, float $size, float $min, string $align = 'C'): void
    {
        $text = self::ascii($text);
        $pdf->SetFont('Helvetica', $style, $min);
        while (strlen($text) > 1 && $pdf->GetStringWidth($text) > $w) {
            $text = rtrim(substr($text, 0, -1));
        }
        $pdf->fitText($x, $y, $w, $size / 2.4, $text, $style, $size, $min, $align);
    }

    private static function front(QrCardPdf $pdf, string $restaurant, object $e, ?string $logo): void
    {
        $pdf->AddPage();
        $pdf->roundRect(0, 0, 54, 36, 0.1, self::BRAND, null);
        $pdf->SetTextColor(255, 255, 255);
        self::line($pdf, 3, 4, 48, mb_strtoupper($restaurant), 'B', 9, 6);
        self::line($pdf, 3, 9, 48, 'E M P L O Y E E', '', 6, 6);
        $cx = 27;
        $pdf->Circle($cx, 36, 14.5, 'F');
        $pdf->SetFillColor(255, 255, 255);
        $photo = Images::file($e->photo_path);
        if ($photo !== null) {
            $pdf->roundRect($cx - 13, 23, 26, 26, 3, [255, 255, 255], null);
            $pdf->Image($photo, $cx - 12, 24, 24, 24, 'JPG');
        } else {
            $pdf->SetFillColor(...self::SOFT);
            $pdf->Circle($cx, 36, 13, 'F');
            $pdf->SetTextColor(...self::BRAND);
            $initials = strtoupper(implode('', array_map(fn ($w) => $w[0] ?? '', array_slice(preg_split('/\s+/', trim(self::ascii($e->name))) ?: [], 0, 2))));
            self::line($pdf, $cx - 13, 32, 26, $initials, 'B', 20, 12);
        }
        $pdf->SetTextColor(...self::INK);
        self::line($pdf, 2, 52.5, 50, $e->name, 'B', 12, 7);
        $pdf->SetTextColor(...self::BRAND);
        self::line($pdf, 2, 58.5, 50, (string) ($e->designation ?? ''), 'B', 8, 6);
        $pdf->SetTextColor(...self::GREY);
        $y = 65;
        foreach (array_filter(['ID' => $e->code, 'Blood' => $e->blood_group, 'Phone' => $e->phone]) as $label => $value) {
            $pdf->SetFont('Helvetica', '', 6.5);
            $pdf->SetXY(7, $y);
            $pdf->Cell(13, 3.5, $label);
            $pdf->SetTextColor(...self::INK);
            $pdf->SetFont('Helvetica', 'B', 7);
            $pdf->Cell(0, 3.5, self::ascii((string) $value));
            $pdf->SetTextColor(...self::GREY);
            $y += 4;
        }
        $pdf->roundRect(0, 81, 54, 5, 0.1, self::BRAND, null);
        $pdf->SetTextColor(255, 255, 255);
        self::line($pdf, 2, 82, 50, 'Joined '.substr((string) $e->joined_on, 0, 10), '', 6, 6);
    }

    private static function back(QrCardPdf $pdf, string $restaurant, object $e): void
    {
        $pdf->AddPage();
        $pdf->roundRect(0, 0, 54, 9, 0.1, self::BRAND, null);
        $pdf->SetTextColor(255, 255, 255);
        self::line($pdf, 3, 3, 48, mb_strtoupper($restaurant), 'B', 8, 5);
        $pdf->SetTextColor(...self::GREY);
        $pdf->SetFont('Helvetica', '', 6);
        $pdf->SetXY(5, 13);
        $pdf->MultiCell(44, 3, self::ascii("This card belongs to $restaurant and must be returned on leaving. If found, please return it to the restaurant."), 0, 'L');
        $y = 28;
        foreach (array_filter(['Father' => $e->father_name, 'Mother' => $e->mother_name, 'Address' => $e->address]) as $label => $value) {
            $pdf->SetTextColor(...self::GREY);
            $pdf->SetFont('Helvetica', '', 6);
            $pdf->SetXY(5, $y);
            $pdf->Cell(44, 3, $label);
            $pdf->SetTextColor(...self::INK);
            $pdf->SetFont('Helvetica', 'B', 7);
            $pdf->SetXY(5, $y + 3);
            $pdf->MultiCell(44, 3.2, self::ascii(mb_substr((string) $value, 0, 90)), 0, 'L');
            $y = $pdf->GetY() + 1.5;
        }
        $file = tempnam(sys_get_temp_dir(), 'idqr');
        file_put_contents($file, Qr::png($e->code, 240));
        try {
            $pdf->Image($file, 19, 60, 16, 16, 'PNG');
        } finally {
            @unlink($file);
        }
        $pdf->SetTextColor(...self::INK);
        self::line($pdf, 2, 77, 50, $e->code, 'B', 8, 6);
        $pdf->SetTextColor(...self::GREY);
        self::line($pdf, 2, 82, 50, 'Software provider: '.Qr::provider(), '', 5, 5);
    }
}
