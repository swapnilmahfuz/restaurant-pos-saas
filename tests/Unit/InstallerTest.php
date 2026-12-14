<?php

namespace Tests\Unit;

use App\Support\Installer;
use PHPUnit\Framework\TestCase;
use ZipArchive;

class InstallerTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir().'/installer-'.bin2hex(random_bytes(6));
        foreach (['storage/app', 'storage/framework', 'storage/logs', 'bootstrap/cache'] as $dir) {
            mkdir($this->base.'/'.$dir, 0755, true);
        }
        file_put_contents($this->base.'/INSTALL-KEY.txt', str_repeat('k', 48)."\n");
        file_put_contents($this->base.'/.env.example', "APP_NAME=\"Restaurant POS\"\nAPP_ENV=local\nAPP_KEY=\nAPP_DEBUG=false\nAPP_URL=http://x\nDB_CONNECTION=sqlite\nSESSION_SECURE_COOKIE=false\n");
        file_put_contents($this->base.'/VERSION', 'v1.0.0');
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->base));
    }

    private function valid(array $override = []): array
    {
        return $override + [
            'app_url' => 'https://pos.example.test', 'db_host' => 'localhost', 'db_name' => 'pos', 'db_user' => 'u', 'db_pass' => 'p',
            'admin_email' => 'admin@example.test', 'admin_password' => 'correct-horse-battery', 'admin_password2' => 'correct-horse-battery',
        ];
    }

    public function test_key_must_match_and_wrong_keys_lock_the_form(): void
    {
        $installer = new Installer($this->base);
        $this->assertTrue($installer->keyOk(str_repeat('k', 48)));
        $this->assertFalse($installer->keyOk(str_repeat('k', 47)));
        $this->assertSame(0, $installer->lockedFor());
        for ($i = 0; $i < 5; $i++) {
            $installer->recordFailure();
        }
        $this->assertGreaterThan(800, $installer->lockedFor());
        $installer->clearFailures();
        $this->assertSame(0, $installer->lockedFor());
    }

    public function test_a_short_key_file_is_never_accepted(): void
    {
        file_put_contents($this->base.'/INSTALL-KEY.txt', 'abc');

        $this->assertFalse((new Installer($this->base))->keyOk('abc'));
    }

    public function test_validation_rejects_weak_or_unsafe_input(): void
    {
        $installer = new Installer($this->base);
        $this->assertSame([], $installer->validate($this->valid()));
        $this->assertArrayHasKey('admin_password', $installer->validate($this->valid(['admin_password' => 'short', 'admin_password2' => 'short'])));
        $this->assertArrayHasKey('admin_password2', $installer->validate($this->valid(['admin_password2' => 'different-different'])));
        $this->assertArrayHasKey('app_url', $installer->validate($this->valid(['app_url' => 'javascript:alert(1)'])));
        $this->assertArrayHasKey('db_name', $installer->validate($this->valid(['db_name' => "pos\nAPP_DEBUG=true"])));
        $this->assertArrayHasKey('admin_email', $installer->validate($this->valid(['admin_email' => 'nope'])));
    }

    public function test_env_text_is_production_and_survives_special_characters(): void
    {
        $installer = new Installer($this->base);
        $password = 'p"a$s\\s #x=1';
        $text = $installer->envText($this->valid(['db_pass' => $password]), 'mariadb', 'base64:abc');
        $values = $installer->parseEnv($text);

        $this->assertSame('production', $values['APP_ENV']);
        $this->assertSame('false', $values['APP_DEBUG']);
        $this->assertSame('base64:abc', $values['APP_KEY']);
        $this->assertSame('mariadb', $values['DB_CONNECTION']);
        $this->assertSame($password, $values['DB_PASSWORD']);
        $this->assertSame('true', $values['SESSION_SECURE_COOKIE']);
        $this->assertSame('Restaurant POS', $values['APP_NAME']);
        $this->assertStringNotContainsString('admin_password', $text);
        $this->assertStringNotContainsString('correct-horse', $text);
    }

    public function test_update_refuses_a_zip_that_is_not_a_release_and_changes_nothing(): void
    {
        $zip = new ZipArchive;
        $path = $this->base.'/restaurant-pos-v9.zip';
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('restaurant-pos/artisan', 'x');
        $zip->addFromString('restaurant-pos/public/install.php', 'evil');
        $zip->close();

        $result = (new Installer($this->base))->applyZip($path);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('not a Restaurant POS release', $result['message']);
        $this->assertFileDoesNotExist($this->base.'/artisan');
        $this->assertSame('v1.0.0', trim((string) file_get_contents($this->base.'/VERSION')));
    }

    public function test_update_will_not_start_over_an_unfinished_update(): void
    {
        file_put_contents($this->base.'/storage/app/update-state.json', json_encode(['from' => 'a', 'to' => 'b']));
        $path = $this->base.'/restaurant-pos-v9.zip';
        (new ZipArchive)->open($path, ZipArchive::CREATE);

        $this->assertFalse((new Installer($this->base))->applyZip($path)['ok']);
    }

    public function test_names_with_traversal_and_the_sites_own_data_are_never_written(): void
    {
        $installer = new Installer($this->base);
        $safe = new \ReflectionMethod($installer, 'safeName');
        $protected = new \ReflectionMethod($installer, 'protected');

        foreach (['../evil.php', 'a/../../evil.php', '/etc/passwd', 'a\\b.php', "a\0b.php", './x', ''] as $name) {
            $this->assertFalse($safe->invoke($installer, $name), $name);
        }
        $this->assertTrue($safe->invoke($installer, 'app/Support/Installer.php'));
        foreach (['.env', 'INSTALL-KEY.txt', 'storage/logs/laravel.log', 'storage/app/installed.lock', 'bootstrap/cache/config.php'] as $name) {
            $this->assertTrue($protected->invoke($installer, $name), $name);
        }
        $this->assertFalse($protected->invoke($installer, 'app/Models/Staff.php'));
    }

    public function test_only_prefixed_release_zips_are_offered_for_update(): void
    {
        touch($this->base.'/restaurant-pos-v1.2.0.zip');
        touch($this->base.'/other.zip');

        $zips = (new Installer($this->base))->updateZips();

        $this->assertSame([$this->base.'/restaurant-pos-v1.2.0.zip'], $zips);
    }

    public function test_installer_refuses_to_run_again_once_locked(): void
    {
        file_put_contents($this->base.'/storage/app/installed.lock', 'x');

        $result = (new Installer($this->base))->run($this->valid());

        $this->assertFalse($result['ok']);
        $this->assertArrayHasKey('_', $result['errors']);
    }
}
