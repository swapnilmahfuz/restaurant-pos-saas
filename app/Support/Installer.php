<?php

namespace App\Support;

use Illuminate\Contracts\Console\Kernel;
use PDO;
use PDOException;

/**
 * The web installer and updater behind public/install.php.
 *
 * It must work BEFORE Laravel can start (no .env, no key, no database) and while an update is half done, so it uses
 * plain PHP only and is loaded directly by install.php, never through vendor/autoload.php. Laravel is started only
 * for the artisan steps (migrate, caches, maintenance mode).
 *
 * Safety: every action needs the secret in INSTALL-KEY.txt; wrong keys are throttled; the installer locks itself
 * after the first install; an update puts the site in maintenance mode, backs up the database and every file it will
 * change, and can put the old files back.
 */
class Installer
{
    public const MIN_PHP = '8.3.0';

    public const ZIP_PREFIX = 'restaurant-pos-v';

    public const ROOT = 'restaurant-pos/';

    /** Needed to install. */
    public const EXTENSIONS = ['pdo_mysql', 'mbstring', 'openssl', 'tokenizer', 'xml', 'ctype', 'json', 'fileinfo'];

    public const WRITABLE = ['storage/app', 'storage/framework', 'storage/logs', 'bootstrap/cache'];

    private const MAX_FAILURES = 5;

    private const LOCK_SECONDS = 900;

    public function __construct(private string $base, private ?string $envPath = null, private ?string $lockPath = null)
    {
        $this->base = rtrim($base, '/\\');
        $this->envPath ??= $this->base.'/.env';
        $this->lockPath ??= $this->base.'/storage/app/installed.lock';
    }

    // ---------------------------------------------------------------- key and throttle

    public function isInstalled(): bool
    {
        return is_file($this->lockPath);
    }

    public function key(): ?string
    {
        $file = $this->base.'/INSTALL-KEY.txt';

        return is_file($file) ? trim((string) file_get_contents($file)) : null;
    }

    public function keyOk(string $given): bool
    {
        $key = $this->key();

        return $key !== null && strlen($key) >= 20 && hash_equals($key, trim($given));
    }

    /** Seconds the key form stays locked after too many wrong keys (0 = open). */
    public function lockedFor(): int
    {
        $state = $this->readJson($this->base.'/storage/app/install-attempts.json');

        return max(0, (int) ($state['until'] ?? 0) - time());
    }

    public function recordFailure(): void
    {
        $file = $this->base.'/storage/app/install-attempts.json';
        $state = $this->readJson($file);
        $count = (int) ($state['count'] ?? 0) + 1;
        $this->writeJson($file, ['count' => $count >= self::MAX_FAILURES ? 0 : $count, 'until' => $count >= self::MAX_FAILURES ? time() + self::LOCK_SECONDS : 0]);
    }

    public function clearFailures(): void
    {
        @unlink($this->base.'/storage/app/install-attempts.json');
    }

    // ---------------------------------------------------------------- requirements

    /** @return array<int,array{label:string,ok:bool,block:bool,hint:string}> */
    public function requirements(): array
    {
        $hostHint = 'Hosting panel: choose it in the PHP settings for this domain.';
        $rows = [['label' => 'PHP '.self::MIN_PHP.' or newer (now '.PHP_VERSION.')', 'ok' => version_compare(PHP_VERSION, self::MIN_PHP, '>='), 'block' => true, 'hint' => 'In the hosting panel, select PHP 8.3 for this domain.']];
        foreach (self::EXTENSIONS as $extension) {
            $rows[] = ['label' => "PHP extension {$extension}", 'ok' => extension_loaded($extension), 'block' => true, 'hint' => $hostHint.' Turn on '.$extension.'.'];
        }
        foreach (self::WRITABLE as $dir) {
            $rows[] = ['label' => "Folder {$dir} is writable", 'ok' => is_dir($this->base.'/'.$dir) && is_writable($this->base.'/'.$dir), 'block' => true, 'hint' => 'File Manager: set the folder permission to 755 (or 775).'];
        }
        $rows[] = ['label' => 'The app folder can create the .env file', 'ok' => is_file($this->envPath) ? is_writable($this->envPath) : is_writable(dirname($this->envPath)), 'block' => true, 'hint' => 'The app folder must be writable once, during install.'];
        $rows[] = ['label' => 'Packages folder (vendor) is present', 'ok' => is_file($this->base.'/vendor/autoload.php'), 'block' => true, 'hint' => 'Upload the release zip, not the source code.'];
        $rows[] = ['label' => 'PHP extension zip (for one-click updates)', 'ok' => class_exists(\ZipArchive::class), 'block' => false, 'hint' => 'Optional. Without it, update by extracting the new zip in File Manager, then press Update.'];

        return $rows;
    }

    public function requirementsOk(): bool
    {
        foreach ($this->requirements() as $row) {
            if ($row['block'] && ! $row['ok']) {
                return false;
            }
        }

        return true;
    }

    // ---------------------------------------------------------------- install

    /** @return array{error:?string,driver:string} */
    public function testDatabase(string $host, int $port, string $name, string $user, string $pass): array
    {
        try {
            $pdo = $this->connect($host, $port, $name, $user, $pass);
            $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
            $tables = (int) $pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
            if ($tables > 0) {
                return ['error' => 'This database is not empty. Create a new empty database.', 'driver' => ''];
            }

            return ['error' => null, 'driver' => stripos($version, 'mariadb') !== false ? 'mariadb' : 'mysql'];
        } catch (PDOException $e) {
            return ['error' => 'Cannot connect to the database: '.$this->plainDbError($e->getMessage()), 'driver' => ''];
        }
    }

    private function connect(string $host, int $port, string $name, string $user, string $pass): PDO
    {
        return new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 8]);
    }

    private function plainDbError(string $message): string
    {
        return match (true) {
            str_contains($message, 'Access denied') => 'wrong database name, user or password, or the user is not added to this database.',
            str_contains($message, 'Unknown database') => 'this database name does not exist.',
            str_contains($message, 'getaddrinfo') || str_contains($message, 'Connection refused') => 'wrong host. Usually it is localhost.',
            default => mb_substr($message, 0, 160),
        };
    }

    /** @return array<string,string> field => message */
    public function validate(array $in): array
    {
        $errors = [];
        foreach (['app_url' => 'Site address', 'db_name' => 'Database name', 'db_user' => 'Database user', 'admin_email' => 'Super Admin email'] as $field => $label) {
            if (trim((string) ($in[$field] ?? '')) === '') {
                $errors[$field] = "{$label} is needed.";
            }
        }
        if (! preg_match('#^https?://[A-Za-z0-9.-]+(:\d+)?(/.*)?$#', trim((string) ($in['app_url'] ?? '')))) {
            $errors['app_url'] = 'The site address must look like https://app.yourdomain.com';
        }
        if (! filter_var(trim((string) ($in['admin_email'] ?? '')), FILTER_VALIDATE_EMAIL)) {
            $errors['admin_email'] = 'Enter a valid email address.';
        }
        $password = (string) ($in['admin_password'] ?? '');
        if (strlen($password) < 15 || strlen($password) > 72 || str_contains($password, "\0")) {
            $errors['admin_password'] = 'The Super Admin password needs 15 to 72 characters.';
        }
        if ($password !== (string) ($in['admin_password2'] ?? '')) {
            $errors['admin_password2'] = 'The two passwords are not the same.';
        }
        foreach (['db_host', 'db_name', 'db_user', 'db_pass', 'admin_email', 'app_url'] as $field) {
            if (preg_match('/[\r\n\0]/', (string) ($in[$field] ?? ''))) {
                $errors[$field] = 'This value has a character that is not allowed.';
            }
        }

        return $errors;
    }

    /** The .env text: .env.example with the real values (fresh APP_KEY, production mode, debug off). */
    public function envText(array $in, string $driver, string $key): string
    {
        $example = (string) file_get_contents($this->base.'/.env.example');
        $url = rtrim(trim($in['app_url']), '/');
        $values = [
            'APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'APP_KEY' => $key, 'APP_URL' => $url,
            'DB_CONNECTION' => $driver, 'DB_HOST' => trim($in['db_host'] ?: 'localhost'), 'DB_PORT' => (string) ((int) ($in['db_port'] ?? 3306) ?: 3306),
            'DB_DATABASE' => trim($in['db_name']), 'DB_USERNAME' => trim($in['db_user']), 'DB_PASSWORD' => (string) $in['db_pass'],
            'LOG_LEVEL' => 'warning', 'SESSION_SECURE_COOKIE' => str_starts_with($url, 'https://') ? 'true' : 'false',
            'DB_FOREIGN_KEYS' => 'true',
        ];
        $lines = preg_split('/\r?\n/', rtrim($example)) ?: [];
        $seen = [];
        foreach ($lines as $i => $line) {
            if (preg_match('/^#?\s*([A-Z0-9_]+)=/', $line, $m) && isset($values[$m[1]]) && ! isset($seen[$m[1]])) {
                $lines[$i] = $m[1].'='.$this->quote($values[$m[1]]);
                $seen[$m[1]] = true;
            }
        }
        foreach ($values as $name => $value) {
            if (! isset($seen[$name])) {
                $lines[] = $name.'='.$this->quote($value);
            }
        }

        return implode("\n", $lines)."\n";
    }

    private function quote(string $value): string
    {
        return preg_match('/^[A-Za-z0-9_.:\/@+=\-]*$/', $value) ? $value : '"'.str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $value).'"';
    }

    /** @return array<string,string> */
    public function parseEnv(string $text): array
    {
        $values = [];
        foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
            if (preg_match('/^([A-Z0-9_]+)=(.*)$/', $line, $m)) {
                $value = $m[2];
                if (strlen($value) >= 2 && $value[0] === '"') {
                    $value = stripcslashes(substr($value, 1, -1));
                }
                $values[$m[1]] = $value;
            }
        }

        return $values;
    }

    /** @return array{ok:bool,errors:array<string,string>} */
    public function run(array $in): array
    {
        if ($this->isInstalled()) {
            return ['ok' => false, 'errors' => ['_' => 'This site is already installed.']];
        }
        if (! $this->requirementsOk()) {
            return ['ok' => false, 'errors' => ['_' => 'Some requirements are not met. Fix the red items first.']];
        }
        $errors = $this->validate($in);
        if ($errors) {
            return ['ok' => false, 'errors' => $errors];
        }
        $in['db_host'] = trim((string) ($in['db_host'] ?? '')) ?: 'localhost';
        $port = (int) ($in['db_port'] ?? 3306) ?: 3306;
        $db = $this->testDatabase($in['db_host'], $port, trim($in['db_name']), trim($in['db_user']), (string) $in['db_pass']);
        if ($db['error'] !== null) {
            return ['ok' => false, 'errors' => ['db_name' => $db['error']]];
        }
        $text = $this->envText($in, $db['driver'], 'base64:'.base64_encode(random_bytes(32)));
        if (file_put_contents($this->envPath, $text, LOCK_EX) === false) {
            return ['ok' => false, 'errors' => ['_' => 'Could not write the .env file.']];
        }
        @chmod($this->envPath, 0600);
        try {
            $this->applyEnv($text);
            $this->artisan(['migrate' => ['--force' => true]]);
            $this->createSuperAdmin($in, $port);
            $this->artisan(['config:cache' => [], 'route:cache' => [], 'view:cache' => []]);
        } catch (\Throwable $e) {
            // The database was verified empty a moment ago, so everything in it was created by this run: clean it so Install can be pressed again.
            @unlink($this->envPath);
            $this->wipeDatabase($in, $port);
            foreach (['bootstrap/cache/config.php'] as $cache) {
                @unlink($this->base.'/'.$cache);
            }

            return ['ok' => false, 'errors' => ['_' => 'The database setup stopped: '.mb_substr($e->getMessage(), 0, 300)]];
        }
        $this->clearFailures();
        $version = is_file($this->base.'/VERSION') ? trim((string) file_get_contents($this->base.'/VERSION')) : 'unknown';
        file_put_contents($this->lockPath, date('c')."\nversion {$version}\n");

        return ['ok' => true, 'errors' => []];
    }

    private function createSuperAdmin(array $in, int $port): void
    {
        $pdo = $this->connect($in['db_host'], $port, trim($in['db_name']), trim($in['db_user']), (string) $in['db_pass']);
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO central_admins (email, password, is_active, created_at, updated_at) VALUES (?, ?, 1, ?, ?)')
            ->execute([strtolower(trim($in['admin_email'])), password_hash((string) $in['admin_password'], PASSWORD_BCRYPT, ['cost' => 12]), $now, $now]);
    }

    private function wipeDatabase(array $in, int $port): void
    {
        try {
            $pdo = $this->connect($in['db_host'], $port, trim($in['db_name']), trim($in['db_user']), (string) $in['db_pass']);
            $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
            foreach ($pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
                $pdo->exec('DROP TABLE IF EXISTS `'.str_replace('`', '``', (string) $table).'`');
            }
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        } catch (\Throwable) {
            // nothing more can be done here; the next Install attempt reports that the database is not empty
        }
    }

    // ---------------------------------------------------------------- update

    public function version(): string
    {
        $file = $this->base.'/VERSION';

        return is_file($file) ? trim((string) file_get_contents($file)) : 'unknown';
    }

    /** Release zips lying in the app folder, its public folder, the folder above it or the web root. Newest first. */
    public function updateZips(?string $docRoot = null): array
    {
        $dirs = array_unique(array_filter([$this->base, $this->base.'/public', dirname($this->base), $docRoot]));
        $found = [];
        foreach ($dirs as $dir) {
            foreach (glob(rtrim($dir, '/\\').'/'.self::ZIP_PREFIX.'*.zip') ?: [] as $file) {
                if (is_file($file)) {
                    $found[$file] = (int) filemtime($file);
                }
            }
        }
        arsort($found);

        return array_keys($found);
    }

    public function pending(): ?array
    {
        return $this->readJson($this->base.'/storage/app/update-state.json') ?: null;
    }

    /** Names that an update never writes, deletes or restores: the site's own data and secrets. */
    private function protected(string $rel): bool
    {
        return $rel === '.env' || $rel === 'INSTALL-KEY.txt' || $rel === 'storage' || str_starts_with($rel, 'storage/') || str_starts_with($rel, 'bootstrap/cache/');
    }

    private function safeName(string $rel): bool
    {
        return $rel !== '' && ! str_starts_with($rel, '/') && ! str_contains($rel, '\\') && ! str_contains($rel, "\0")
            && ! in_array('..', explode('/', $rel), true) && ! in_array('.', explode('/', rtrim($rel, '/')), true);
    }

    /**
     * Step 1 of an update. Checks the zip, puts the site in maintenance mode, backs up the database and every file about
     * to change, then puts the new files in place. The new code must be started by a fresh request, so the database step
     * is a second press ({@see finishUpdate()}).
     *
     * @return array{ok:bool,message:string,version?:string}
     */
    public function applyZip(string $zipPath): array
    {
        if (! class_exists(\ZipArchive::class)) {
            return ['ok' => false, 'message' => 'The server cannot open zip files. Extract the zip in File Manager instead, then press Update.'];
        }
        if ($this->pending() !== null) {
            return ['ok' => false, 'message' => 'A previous update is not finished. Press "Finish update" or "Put the old files back" first.'];
        }
        $zip = new \ZipArchive;
        if ($zip->open($zipPath) !== true) {
            return ['ok' => false, 'message' => 'The zip file cannot be opened. Upload it again.'];
        }
        @set_time_limit(300);
        foreach (['artisan', 'vendor/autoload.php', 'public/index.php', 'app/Support/Installer.php', 'VERSION', 'MANIFEST.txt'] as $must) {
            if ($zip->locateName(self::ROOT.$must) === false) {
                $zip->close();

                return ['ok' => false, 'message' => 'This is not a Restaurant POS release zip (missing '.$must.').'];
            }
        }
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (! str_starts_with($name, self::ROOT)) {
                continue;
            }
            $rel = substr($name, strlen(self::ROOT));
            if ($rel === '' || ! $this->safeName($rel) || $this->protected(rtrim($rel, '/'))) {
                continue;
            }
            $entries[$i] = $rel;
        }
        $newVersion = trim((string) $zip->getFromName(self::ROOT.'VERSION'));
        $oldVersion = $this->version();
        $stamp = date('Ymd-His');
        $backups = $this->base.'/storage/app/backups';
        is_dir($backups) || @mkdir($backups, 0700, true);
        file_put_contents($backups.'/.htaccess', "Require all denied\nDeny from all\n");

        try {
            $databaseBackup = $this->backupDatabase($backups, $stamp);
            $this->artisan(['down' => ['--retry' => 60]]);
        } catch (\Throwable $e) {
            $zip->close();

            return ['ok' => false, 'message' => 'Nothing was changed. The backup or maintenance step failed: '.mb_substr($e->getMessage(), 0, 250)];
        }

        // Back up every file about to be overwritten or removed, and remember which files are new.
        $oldManifest = $this->manifest($this->base.'/MANIFEST.txt');
        $newManifest = $this->manifestFromText((string) $zip->getFromName(self::ROOT.'MANIFEST.txt'));
        $filesBackup = $backups.'/files-'.$stamp.'.zip';
        $backup = new \ZipArchive;
        $created = [];
        if ($backup->open($filesBackup, \ZipArchive::CREATE) !== true) {
            $zip->close();
            $this->artisan(['up' => []]);

            return ['ok' => false, 'message' => 'Nothing was changed. Could not create the file backup in storage/app/backups.'];
        }
        $removals = array_values(array_filter(array_diff($oldManifest, $newManifest), fn ($rel) => $this->safeName($rel) && ! $this->protected($rel) && is_file($this->base.'/'.$rel)));
        foreach ($entries as $i => $rel) {
            $existing = $this->base.'/'.$rel;
            if (! str_ends_with($rel, '/') && is_file($existing) && filesize($existing) === ($zip->statIndex($i)['size'] ?? -1) && md5_file($existing) === md5((string) $zip->getFromIndex($i))) {
                unset($entries[$i]);   // identical file: nothing to write and nothing to back up

                continue;
            }
            if (! str_ends_with($rel, '/') && is_file($this->base.'/'.$rel)) {
                $backup->addFile($this->base.'/'.$rel, $rel);
            } elseif (! str_ends_with($rel, '/')) {
                $created[] = $rel;
            }
        }
        foreach ($removals as $rel) {
            $backup->addFile($this->base.'/'.$rel, $rel);
        }
        $backup->addFromString('_created.txt', implode("\n", $created));
        $backup->close();
        // addFile reads at close(); only now is it safe to change the files.

        $last = null;
        $count = 0;
        foreach ($entries as $i => $rel) {
            $target = $this->base.'/'.$rel;
            if (str_ends_with($rel, '/')) {
                is_dir($target) || @mkdir($target, 0755, true);

                continue;
            }
            if ($rel === 'public/install.php') {
                $last = $i;      // this very page is replaced at the very end

                continue;
            }
            if (! $this->writeAtomic($target, $zip->getFromIndex($i))) {
                $zip->close();
                $this->restore($filesBackup);   // leave the old version intact, not a mix of both
                $this->artisan(['up' => []]);

                return ['ok' => false, 'message' => 'Could not write '.$rel.'. The old files were put back. Check the folder permissions and press Update again.'];
            }
            $count++;
        }
        foreach ($removals as $rel) {
            @unlink($this->base.'/'.$rel);
        }
        if ($last !== null) {
            $this->writeAtomic($this->base.'/public/install.php', $zip->getFromIndex($last));
        }
        $zip->close();
        @unlink($zipPath);   // the zip must not stay in a web folder

        $this->writeJson($this->base.'/storage/app/update-state.json', [
            'from' => $oldVersion, 'to' => $newVersion, 'files_backup' => basename($filesBackup),
            'database_backup' => basename($databaseBackup), 'at' => date('c'),
        ]);
        $this->prune($backups);

        return ['ok' => true, 'message' => "New files are in ({$count} files). The site is in maintenance mode until the next step.", 'version' => $newVersion];
    }

    /**
     * Step 2: database changes and caches with the NEW code, then the site comes back.
     *
     * @return array{ok:bool,message:string}
     */
    public function finishUpdate(): array
    {
        try {
            $this->artisan(['migrate' => ['--force' => true], 'optimize:clear' => [], 'config:cache' => [], 'route:cache' => [], 'view:cache' => []]);
            $this->artisan(['up' => []]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => 'The database step stopped, so the site stays in maintenance mode: '.mb_substr($e->getMessage(), 0, 300)
                .' Choose "Put the old files back". The database backup is in storage/app/backups.'];
        }
        $state = $this->pending();
        @unlink($this->base.'/storage/app/update-state.json');
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }

        return ['ok' => true, 'message' => 'Updated'.($state ? ' to '.$state['to'] : '').'. The site is back online.'];
    }

    /** Put the files saved by the last update back and bring the site up. The database is not touched. */
    public function rollbackFiles(): array
    {
        $state = $this->pending();
        if ($state === null) {
            return ['ok' => false, 'message' => 'There is no unfinished update to undo.'];
        }
        $file = $this->base.'/storage/app/backups/'.basename((string) $state['files_backup']);
        if (! is_file($file)) {
            return ['ok' => false, 'message' => 'The file backup is missing. Upload the old release zip and press Update.'];
        }
        if (! $this->restore($file)) {
            return ['ok' => false, 'message' => 'The old files could not be restored. Check the folder permissions.'];
        }
        @unlink($this->base.'/storage/app/update-state.json');
        try {
            $this->artisan(['up' => []]);
        } catch (\Throwable) {
            @unlink($this->base.'/storage/framework/down');
            @unlink($this->base.'/storage/framework/maintenance.php');
        }
        $note = ' If the database step had already run, the database backup is in storage/app/backups/'.basename((string) $state['database_backup']).'.';

        return ['ok' => true, 'message' => 'The old files ('.$state['from'].') are back and the site is online.'.$note];
    }

    private function restore(string $backupZip): bool
    {
        $zip = new \ZipArchive;
        if ($zip->open($backupZip) !== true) {
            return false;
        }
        $ok = true;
        foreach (array_filter(explode("\n", (string) $zip->getFromName('_created.txt'))) as $rel) {
            if ($this->safeName($rel) && ! $this->protected($rel) && $rel !== 'public/install.php') {
                @unlink($this->base.'/'.$rel);
            }
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $rel = (string) $zip->getNameIndex($i);
            if ($rel === '_created.txt' || ! $this->safeName($rel) || $this->protected($rel) || str_ends_with($rel, '/')) {
                continue;
            }
            $ok = $this->writeAtomic($this->base.'/'.$rel, $zip->getFromIndex($i)) && $ok;
        }
        $zip->close();

        return $ok;
    }

    private function writeAtomic(string $target, string|false $data): bool
    {
        if ($data === false) {
            return false;
        }
        is_dir(dirname($target)) || @mkdir(dirname($target), 0755, true);
        $temporary = $target.'.part'.getmypid();
        if (file_put_contents($temporary, $data) === false) {
            @unlink($temporary);

            return false;
        }

        return @rename($temporary, $target) || (@unlink($temporary) && false);
    }

    /** @return array<int,string> */
    private function manifest(string $file): array
    {
        return is_file($file) ? $this->manifestFromText((string) file_get_contents($file)) : [];
    }

    /** @return array<int,string> */
    private function manifestFromText(string $text): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", $text))));
    }

    /** A plain PHP database dump, so a failed update can be undone even without shell access. */
    private function backupDatabase(string $dir, string $stamp): string
    {
        $env = $this->parseEnv((string) @file_get_contents($this->envPath));
        $pdo = $this->connect($env['DB_HOST'] ?? 'localhost', (int) ($env['DB_PORT'] ?? 3306), $env['DB_DATABASE'] ?? '', $env['DB_USERNAME'] ?? '', $env['DB_PASSWORD'] ?? '');
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $path = $dir.'/db-'.$stamp.'.sql';
        $out = fopen($path, 'wb');
        if ($out === false) {
            throw new \RuntimeException('cannot write the database backup');
        }
        @chmod($path, 0600);
        fwrite($out, "SET FOREIGN_KEY_CHECKS=0;\nSET NAMES utf8mb4;\n");
        $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            $name = '`'.str_replace('`', '``', (string) $table).'`';
            $create = $pdo->query("SHOW CREATE TABLE {$name}")->fetch(PDO::FETCH_NUM);
            fwrite($out, "DROP TABLE IF EXISTS {$name};\n".$create[1].";\n");
            $batch = [];
            $rows = $pdo->query("SELECT * FROM {$name}");
            while ($row = $rows->fetch(PDO::FETCH_NUM)) {
                $batch[] = '('.implode(',', array_map(fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $row)).')';
                if (count($batch) >= 200) {
                    fwrite($out, "INSERT INTO {$name} VALUES ".implode(',', $batch).";\n");
                    $batch = [];
                }
            }
            $rows->closeCursor();
            if ($batch) {
                fwrite($out, "INSERT INTO {$name} VALUES ".implode(',', $batch).";\n");
            }
        }
        fwrite($out, "SET FOREIGN_KEY_CHECKS=1;\n");
        fclose($out);

        return $path;
    }

    private function prune(string $dir): void
    {
        foreach (['db-*.sql' => 3, 'files-*.zip' => 3] as $pattern => $keep) {
            $files = glob($dir.'/'.$pattern) ?: [];
            rsort($files);
            foreach (array_slice($files, $keep) as $old) {
                @unlink($old);
            }
        }
    }

    // ---------------------------------------------------------------- artisan and helpers

    private function applyEnv(string $envText): void
    {
        // real environment variables win over the .env file, so the settings are certain to be the ones just typed
        foreach ($this->parseEnv($envText) as $name => $value) {
            putenv($name.'='.$value);
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
    }

    /** @param array<string,array<string,mixed>> $commands */
    private function artisan(array $commands): void
    {
        chdir($this->base);
        require_once $this->base.'/vendor/autoload.php';
        $app = require $this->base.'/bootstrap/app.php';
        $kernel = $app->make(Kernel::class);
        $kernel->bootstrap();
        foreach ($commands as $command => $arguments) {
            if ($kernel->call($command, $arguments) !== 0) {
                throw new \RuntimeException("{$command} failed: ".trim($kernel->output()));
            }
        }
    }

    private function readJson(string $file): array
    {
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($data) ? $data : [];
    }

    private function writeJson(string $file, array $data): void
    {
        file_put_contents($file, json_encode($data), LOCK_EX);
    }

    public const PHP_CLI_CANDIDATES = [
        '/usr/local/lsws/lsphp83/bin/php', '/usr/local/lsws/lsphp84/bin/php',
        '/opt/cpanel/ea-php83/root/usr/bin/php', '/opt/cpanel/ea-php84/root/usr/bin/php',
    ];

    public function phpCli(): string
    {
        foreach (self::PHP_CLI_CANDIDATES as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return PHP_BINARY ?: 'php';
    }

    /** The cron line the owner pastes into the hosting panel's Cron Jobs screen. */
    public function cronLine(): string
    {
        return "* * * * * {$this->phpCli()} {$this->base}/artisan schedule:run >> /dev/null 2>&1";
    }
}
