<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * A thermal roll is about 272px wide, so a phone style (max-width) also matches when a receipt or kitchen slip is printed.
 * v0.12.54 let phone header styles reach the printer and every receipt came out with a long blank tail. New responsive
 * rules must therefore be written as "@media screen and (max-width: ...)". The counts below are the rules that existed
 * (and were checked) before; adding one without "screen and" fails here.
 */
class PrintSafetyTest extends TestCase
{
    private const KNOWN_PLAIN = [
        'app.css' => 12, 'css/active.css' => 2, 'css/cash.css' => 3, 'css/central.css' => 1, 'css/dashboard.css' => 3, 'css/expenses.css' => 1,
        'css/history.css' => 1, 'css/hr.css' => 4, 'css/pos-pay.css' => 3, 'css/pos-sale.css' => 6, 'css/settings.css' => 3, 'css/shop.css' => 1, 'css/supply.css' => 1,
    ];

    public function test_new_responsive_rules_are_screen_only_so_printed_slips_are_never_affected(): void
    {
        $files = array_merge(['app.css'], array_map(fn ($path) => 'css/'.basename($path), glob(public_path('css/*.css')) ?: []));
        foreach (array_unique($files) as $file) {
            if (in_array($file, ['css/dark.css', 'css/pos-slips.css'], true)) {
                continue;
            }
            $plain = preg_match_all('/@media\s*\((?:max|min)-width/', file_get_contents(public_path($file)));
            $this->assertLessThanOrEqual(self::KNOWN_PLAIN[$file] ?? 0, $plain, "{$file} has a new responsive rule without \"screen and\". Use @media screen and (max-width: ...) so receipts and kitchen slips never pick it up.");
        }
    }

    public function test_the_guest_request_sheet_and_header_never_print(): void
    {
        $css = file_get_contents(public_path('app.css'));
        $this->assertStringContainsString('@media print { #guest-alerts, #guest-scrim, #guest-bar, .guest-bar { display: none !important; } }', $css);
        $this->assertStringContainsString('.sidebar, .shell > header, .no-print', file_get_contents(public_path('css/pos-slips.css')));
    }
}
