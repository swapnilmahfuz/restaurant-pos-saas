<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Locked screens (docs/UI_LOCK.md) must not change by accident while another item is built.
 * A PR that is meant to change one runs `php bin/ui-lock.php` and says so in its description.
 */
class UiLockTest extends TestCase
{
    public static function files(): array
    {
        $lock = json_decode(file_get_contents(dirname(__DIR__, 2).'/docs/ui-lock.json'), true, 512, JSON_THROW_ON_ERROR);
        $rows = [];
        foreach ($lock['screens'] as $name => $screen) {
            if ($screen['status'] !== 'locked') {
                continue;
            }
            foreach ($screen['files'] as $file => $hash) {
                $rows[$name.': '.$file] = [$name, $file, $hash];
            }
        }

        return $rows;
    }

    #[DataProvider('files')]
    public function test_locked_screen_file_is_unchanged(string $name, string $file, string $hash): void
    {
        $this->assertSame($hash, hash_file('sha256', base_path($file)),
            "The locked screen '$name' changed ($file). If this is intended, run php bin/ui-lock.php and explain it in the PR; otherwise undo the change.");
    }
}
