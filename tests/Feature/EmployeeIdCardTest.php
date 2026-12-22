<?php

namespace Tests\Feature;

use App\Domain\Payroll\EmployeeIdCard;
use Tests\TestCase;

class EmployeeIdCardTest extends TestCase
{
    public function test_picture_is_cropped_round_with_transparent_corners(): void
    {
        $src = imagecreatetruecolor(600, 300);
        imagefill($src, 0, 0, imagecolorallocate($src, 200, 30, 30));
        $file = tempnam(sys_get_temp_dir(), 'ph');
        imagejpeg($src, $file);

        $round = EmployeeIdCard::circle($file, 100);
        $this->assertNotNull($round);
        $img = imagecreatefrompng($round);
        $this->assertSame([100, 100], [imagesx($img), imagesy($img)]);
        $this->assertSame(127, (imagecolorat($img, 1, 1) >> 24) & 127);
        $this->assertSame(0, (imagecolorat($img, 50, 50) >> 24) & 127);
        @unlink($file);
        @unlink($round);
        $this->assertNull(EmployeeIdCard::circle('/nonexistent/file.jpg'));
    }

    public function test_card_pdf_has_two_pages_without_photo(): void
    {
        $pdf = EmployeeIdCard::pdf('Test Cafe', (object) [
            'code' => 'TST-0001', 'name' => 'Ayesha Rahman', 'designation' => 'Cashier', 'blood_group' => null,
            'phone' => null, 'joined_on' => '2026-01-02', 'father_name' => null, 'mother_name' => null,
            'address' => null, 'photo_path' => null,
        ]);
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertSame(2, preg_match_all('#/Type /Page\b#', $pdf));
    }
}
