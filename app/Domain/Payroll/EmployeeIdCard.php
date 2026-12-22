<?php

namespace App\Domain\Payroll;

use App\Domain\Tables\Qr;
use App\Domain\Tables\QrCardPdf;
use App\Support\Images;

/**
 * Staff ID card as a PDF: card size 54 x 86 mm, page one the front (round picture on a coloured dome, name, role, ID code,
 * blood group, phone), page two the back (restaurant, details and a QR of the ID code only). Made from the employee record each
 * time, so it is always current. Nothing secret is printed: no salary, no NID number.
 */
final class EmployeeIdCard
{
    private const BRAND = [154, 79, 50];

    private const DARK = [118, 56, 32];

    private const LIGHT = [178, 108, 80];

    private const SOFT = [248, 235, 228];

    private const INK = [42, 36, 32];

    private const GREY = [125, 112, 104];

    private const WHITE = [255, 255, 255];

    public static function pdf(string $restaurant, object $employee, ?string $logo = null): string
    {
        $pdf = new QrCardPdf('P', 'mm', [54, 86]);
        $pdf->SetAutoPageBreak(false);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetTitle('ID card '.$employee->code, true);
        $temp = [];
        try {
            self::front($pdf, $restaurant, $employee, $logo, $temp);
            self::back($pdf, $restaurant, $employee, $temp);

            return $pdf->Output('S');
        } finally {
            foreach ($temp as $file) {
                @unlink($file);
            }
        }
    }

    private static function ascii(?string $text): string
    {
        return mb_convert_encoding((string) $text, 'ISO-8859-1', 'UTF-8');
    }

    /** One line of text that shrinks to $min and is then cut, so it always fits $w. */
    private static function line(QrCardPdf $pdf, float $x, float $y, float $w, string $text, string $style, float $size, float $min, string $align = 'C'): void
    {
        $text = self::ascii($text);
        $pdf->SetFont('Helvetica', $style, $min);
        while (strlen($text) > 1 && $pdf->GetStringWidth($text) > $w) {
            $text = rtrim(substr($text, 0, -1));
        }
        $pdf->fitText($x, $y, $w, $size / 2.4, $text, $style, $size, $min, $align);
    }

    /**
     * Any picture becomes a round one: the middle square (a little above the centre, where faces are) is cut out, scaled and
     * given a transparent outside. Returns a temporary PNG with an alpha channel, or null when the file cannot be read.
     */
    public static function circle(string $file, int $size = 420): ?string
    {
        $source = @imagecreatefromstring((string) @file_get_contents($file));
        if ($source === false) {
            return null;
        }
        [$w, $h] = [imagesx($source), imagesy($source)];
        $edge = min($w, $h);
        $x = (int) (($w - $edge) / 2);
        $y = (int) (($h - $edge) * 0.25);
        $target = imagecreatetruecolor($size, $size);
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagefill($target, 0, 0, imagecolorallocatealpha($target, 255, 255, 255, 127));
        imagecopyresampled($target, $source, 0, 0, $x, $y, $size, $size, $edge, $edge);
        $r = $size / 2;
        for ($py = 0; $py < $size; $py++) {
            for ($px = 0; $px < $size; $px++) {
                $d = sqrt(($px + .5 - $r) ** 2 + ($py + .5 - $r) ** 2);
                if ($d > $r) {
                    imagesetpixel($target, $px, $py, imagecolorallocatealpha($target, 255, 255, 255, 127));
                } elseif ($d > $r - 1.2) {                                                  // a one pixel soft edge
                    $c = imagecolorat($target, $px, $py);
                    imagesetpixel($target, $px, $py, imagecolorallocatealpha($target, ($c >> 16) & 255, ($c >> 8) & 255, $c & 255, (int) (127 * ($d - ($r - 1.2)) / 1.2)));
                }
            }
        }
        $out = tempnam(sys_get_temp_dir(), 'idp').'.png';
        imagepng($target, $out);

        return $out;
    }

    private static function dome(QrCardPdf $pdf, float $h, float $radius, float $centre): void
    {
        $pdf->SetFillColor(...self::BRAND);
        $pdf->Rect(0, 0, 54, $h, 'F');
        $pdf->Circle(27, $centre, $radius, 'F');
        // soft decorative rings in the corners (the page edge cuts them)
        $pdf->SetFillColor(...self::LIGHT);
        $pdf->Circle(2, 2, 15, 'F');
        $pdf->SetFillColor(...self::DARK);
        $pdf->Circle(52, 4, 11, 'F');
        $pdf->SetFillColor(...self::BRAND);
        $pdf->Circle(3, 3, 10, 'F');
        $pdf->Circle(50, 6, 7, 'F');
    }

    private static function front(QrCardPdf $pdf, string $restaurant, object $e, ?string $logo, array &$temp): void
    {
        $pdf->AddPage();
        self::dome($pdf, 26, 38, 12);
        // restaurant, with the logo in a white badge when one was uploaded
        $nameX = 4;
        $nameW = 46;
        if ($logo !== null) {
            $pdf->SetFillColor(...self::WHITE);
            $pdf->Circle(10.5, 8.5, 5, 'F');
            $pdf->Image($logo, 6.5, 4.5, 8, 8, 'JPG');
            $nameX = 17;
            $nameW = 33;
        }
        $pdf->SetTextColor(...self::WHITE);
        self::line($pdf, $nameX, $logo ? 5.2 : 5.5, $nameW, mb_strtoupper($restaurant), 'B', 8.5, 5.5, $logo ? 'L' : 'C');
        self::line($pdf, $nameX, $logo ? 9.6 : 10.2, $nameW, 'E M P L O Y E E', '', 5.5, 5.5, $logo ? 'L' : 'C');
        // round picture in a white ring
        $cx = 27;
        $cy = 33;
        $pdf->SetFillColor(...self::SOFT);
        $pdf->Circle($cx, $cy, 17.8, 'F');
        $pdf->SetFillColor(...self::WHITE);
        $pdf->Circle($cx, $cy, 16.6, 'F');
        $photo = Images::file($e->photo_path);
        $round = $photo !== null ? self::circle($photo) : null;
        if ($round !== null) {
            $temp[] = $round;
            $pdf->Image($round, $cx - 15, $cy - 15, 30, 30, 'PNG');
        } else {
            $pdf->SetFillColor(...self::SOFT);
            $pdf->Circle($cx, $cy, 15, 'F');
            $pdf->SetTextColor(...self::BRAND);
            $initials = strtoupper(implode('', array_map(fn ($w) => $w[0] ?? '', array_slice(preg_split('/\s+/', trim(self::ascii($e->name))) ?: [], 0, 2))));
            self::line($pdf, $cx - 14, $cy - 4.5, 28, $initials, 'B', 22, 12);
        }
        // name and role
        $pdf->SetTextColor(...self::INK);
        self::line($pdf, 2, 53, 50, $e->name, 'B', 12.5, 7);
        $role = (string) ($e->designation ?? '');
        if ($role !== '') {
            $pdf->SetFont('Helvetica', 'B', 7);
            $width = min(46, $pdf->GetStringWidth(self::ascii(mb_strtoupper($role))) + 8);
            $pdf->roundRect(27 - $width / 2, 59.4, $width, 5, 2.5, self::SOFT, null);
            $pdf->SetTextColor(...self::BRAND);
            self::line($pdf, 27 - $width / 2 + 1, 60.5, $width - 2, mb_strtoupper($role), 'B', 7, 5);
        }
        // ID and blood group in two small boxes, phone under them
        $boxes = array_filter(['ID' => $e->code, 'BLOOD' => $e->blood_group]);
        $x = 27 - (count($boxes) === 2 ? 22.5 : 11);
        foreach ($boxes as $label => $value) {
            $pdf->roundRect($x, 67.5, count($boxes) === 2 ? 21.5 : 22, 7.6, 1.8, null, [232, 223, 216]);
            $pdf->SetTextColor(...self::GREY);
            self::line($pdf, $x, 68.1, $label === 'ID' && count($boxes) === 2 ? 21.5 : 22, $label, '', 4.5, 4.5);
            $pdf->SetTextColor(...self::INK);
            self::line($pdf, $x, 70.6, count($boxes) === 2 ? 21.5 : 22, (string) $value, 'B', 7.5, 5.5);
            $x += 23.5;
        }
        $pdf->SetTextColor(...self::GREY);
        if (filled($e->phone)) {
            self::line($pdf, 2, 76, 50, (string) $e->phone, '', 6.5, 5.5);
        }
        $pdf->SetFillColor(...self::BRAND);
        $pdf->Rect(0, 81.5, 54, 4.5, 'F');
        $pdf->SetTextColor(...self::WHITE);
        self::line($pdf, 2, 82.4, 50, 'Joined '.substr((string) $e->joined_on, 0, 10), '', 5.5, 5);
    }

    private static function back(QrCardPdf $pdf, string $restaurant, object $e, array &$temp): void
    {
        $pdf->AddPage();
        self::dome($pdf, 12, 22, 2);
        $pdf->SetTextColor(...self::WHITE);
        self::line($pdf, 3, 6, 48, mb_strtoupper($restaurant), 'B', 9, 5.5);
        self::line($pdf, 3, 11, 48, 'E M P L O Y E E   C A R D', '', 5, 5);
        $pdf->SetTextColor(...self::GREY);
        $pdf->SetFont('Helvetica', '', 5.8);
        $pdf->SetXY(6, 27);
        $pdf->MultiCell(42, 2.9, self::ascii("This card belongs to $restaurant and must be returned on leaving. If found, please return it to the restaurant."), 0, 'C');
        $y = 38;
        foreach (array_filter(['FATHER' => $e->father_name, 'MOTHER' => $e->mother_name, 'ADDRESS' => $e->address]) as $label => $value) {
            $pdf->SetTextColor(...self::BRAND);
            $pdf->SetFont('Helvetica', 'B', 4.8);
            $pdf->SetXY(6, $y);
            $pdf->Cell(42, 2.6, $label);
            $pdf->SetTextColor(...self::INK);
            $pdf->SetFont('Helvetica', 'B', 6.8);
            $pdf->SetXY(6, $y + 2.7);
            $pdf->MultiCell(42, 3, self::ascii(mb_substr((string) $value, 0, 44)), 0, 'L');
            $y = $pdf->GetY() + 1.6;
        }
        $file = tempnam(sys_get_temp_dir(), 'idqr');
        $temp[] = $file;
        file_put_contents($file, Qr::png($e->code, 240));
        $pdf->roundRect(18, 62, 18, 18, 2, self::WHITE, [232, 223, 216]);
        $pdf->Image($file, 19.5, 63.5, 15, 15, 'PNG');
        $pdf->SetTextColor(...self::INK);
        self::line($pdf, 2, 80.2, 50, $e->code, 'B', 6.5, 5);
        $pdf->SetTextColor(...self::GREY);
        self::line($pdf, 2, 83.4, 50, 'Software provider: '.Qr::provider(), '', 4.4, 4);
    }
}
