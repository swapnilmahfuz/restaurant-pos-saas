<?php

namespace App\Domain\Tables;

use FPDF;

/** FPDF with the few drawing helpers the table cards need (rounded boxes, circles, text that shrinks to fit). */
final class QrCardPdf extends FPDF
{
    /** @param ?array{int,int,int} $fill  @param ?array{int,int,int} $line */
    public function roundRect(float $x, float $y, float $w, float $h, float $r, ?array $fill, ?array $line): void
    {
        $k = $this->k;
        $hp = $this->h;
        $m = 0.5523;
        $r = min($r, $w / 2, $h / 2);
        $c = $r * $m;
        if ($fill) {
            $this->SetFillColor(...$fill);
        }
        if ($line) {
            $this->SetDrawColor(...$line);
            $this->SetLineWidth(0.3);
        }
        $this->_out(sprintf('%.2F %.2F m', ($x + $r) * $k, ($hp - $y) * $k));
        $this->_out(sprintf('%.2F %.2F l', ($x + $w - $r) * $k, ($hp - $y) * $k));
        $this->curve($x + $w - $r + $c, $y, $x + $w, $y + $r - $c, $x + $w, $y + $r);
        $this->_out(sprintf('%.2F %.2F l', ($x + $w) * $k, ($hp - ($y + $h - $r)) * $k));
        $this->curve($x + $w, $y + $h - $r + $c, $x + $w - $r + $c, $y + $h, $x + $w - $r, $y + $h);
        $this->_out(sprintf('%.2F %.2F l', ($x + $r) * $k, ($hp - ($y + $h)) * $k));
        $this->curve($x + $r - $c, $y + $h, $x, $y + $h - $r + $c, $x, $y + $h - $r);
        $this->_out(sprintf('%.2F %.2F l', $x * $k, ($hp - ($y + $r)) * $k));
        $this->curve($x, $y + $r - $c, $x + $r - $c, $y, $x + $r, $y);
        $this->_out($fill && $line ? 'B' : ($fill ? 'f' : 'S'));
    }

    public function Circle(float $x, float $y, float $r, string $style = 'D'): void
    {
        $k = $this->k;
        $hp = $this->h;
        $m = 0.5523 * $r;
        $this->_out(sprintf('%.2F %.2F m', ($x + $r) * $k, ($hp - $y) * $k));
        $this->curve($x + $r, $y + $m, $x + $m, $y + $r, $x, $y + $r);
        $this->curve($x - $m, $y + $r, $x - $r, $y + $m, $x - $r, $y);
        $this->curve($x - $r, $y - $m, $x - $m, $y - $r, $x, $y - $r);
        $this->curve($x + $m, $y - $r, $x + $r, $y - $m, $x + $r, $y);
        $this->_out($style === 'F' ? 'f' : 'S');
    }

    /** One line of text in a box; the font shrinks (not below $min) until it fits, and is cut with ".." if it still does not. */
    public function fitText(float $x, float $y, float $w, float $h, string $text, string $style, float $size, float $min, string $align): void
    {
        $this->SetFont('Helvetica', $style, $size);
        while ($size > $min && $this->GetStringWidth($text) > $w) {
            $size -= 0.5;
            $this->SetFont('Helvetica', $style, $size);
        }
        while (strlen($text) > 3 && $this->GetStringWidth($text) > $w) {
            $text = substr($text, 0, -2);
            $text = rtrim($text).'..';
            $text = str_replace('....', '..', $text);
        }
        $this->SetXY($x, $y);
        $this->Cell($w, $h, $text, 0, 0, $align);
    }

    private function curve(float $x1, float $y1, float $x2, float $y2, float $x3, float $y3): void
    {
        $this->_out(sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c', $x1 * $this->k, ($this->h - $y1) * $this->k, $x2 * $this->k, ($this->h - $y2) * $this->k, $x3 * $this->k, ($this->h - $y3) * $this->k));
    }
}
