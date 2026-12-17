<?php

namespace Tests\Feature;

use Tests\TestCase;

class FaviconTest extends TestCase
{
    public function test_icon_files_exist_and_login_page_links_them(): void
    {
        foreach (['favicon.ico', 'icons/favicon-32.png', 'icons/favicon-16.png', 'icons/apple-touch-icon.png'] as $f) {
            $this->assertFileExists(public_path($f));
        }

        $this->get('/staff/login')->assertOk()->assertSee('/icons/favicon-32.png', false);
    }
}
