<?php

/**
 * One-page installer and updater. Open https://YOUR-DOMAIN/install.php after uploading the release zip.
 * It needs the key written in INSTALL-KEY.txt (in the app folder, one level above this "public" folder).
 * Plain PHP on purpose: Laravel cannot start before it has a .env and a database, and an update can leave
 * vendor/ half replaced, so this page loads only app/Support/Installer.php.
 */

use App\Support\Installer;

error_reporting(E_ALL);
ini_set('display_errors', '0');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

$base = dirname(__DIR__);
if (! is_file($base.'/app/Support/Installer.php')) {
    http_response_code(500);
    exit('The app files are missing. Upload the release zip (not the source code).');
}
require $base.'/app/Support/Installer.php';

$in = new Installer($base);
$h = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$post = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : [];
$errors = [];
$done = false;
$result = null;

if ($in->key() === null) {
    http_response_code(500);
    exit('INSTALL-KEY.txt is missing from the app folder. Use the official release zip.');
}
$wait = $in->lockedFor();
$keyOk = false;
if ($post !== []) {
    if ($wait > 0) {
        $errors['install_key'] = 'Too many wrong keys. Try again in '.ceil($wait / 60).' minutes.';
    } elseif ($in->keyOk((string) ($post['install_key'] ?? ''))) {
        $keyOk = true;
        $in->clearFailures();
    } else {
        $in->recordFailure();
        sleep(1);
        $errors['install_key'] = 'The install key is not correct. It is the text inside INSTALL-KEY.txt.';
    }
}
$action = (string) ($post['do'] ?? '');
if ($keyOk && ! $in->isInstalled() && $action === 'install') {
    $r = $in->run($post);
    $errors = $r['errors'];
    $done = $r['ok'];
}
if ($keyOk && $in->isInstalled()) {
    if ($action === 'update') {
        $zips = $in->updateZips($_SERVER['DOCUMENT_ROOT'] ?? null);
        $result = $zips !== [] ? $in->applyZip($zips[0]) : $in->finishUpdate();
    } elseif ($action === 'finish') {
        $result = $in->finishUpdate();
    } elseif ($action === 'rollback') {
        $result = $in->rollbackFiles();
    }
}
$installed = $in->isInstalled();
$pending = $installed ? $in->pending() : null;
$waitingZips = $installed ? $in->updateZips($_SERVER['DOCUMENT_ROOT'] ?? null) : [];
$val = fn ($k, $d = '') => $h($post[$k] ?? $d);
$guessUrl = (! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http').'://'.($_SERVER['HTTP_HOST'] ?? 'localhost');
$field = fn ($name, $label, $type = 'text', $default = '') => '<label for="'.$name.'">'.$h($label).'</label><input id="'.$name.'" name="'.$name.'" type="'.$type.'" value="'.($type === 'password' ? '' : $val($name, $default)).'" autocomplete="off">'
    .(isset($errors[$name]) ? '<p class="err">'.$h($errors[$name]).'</p>' : '');
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<title>Install · Restaurant POS</title>
<link rel="icon" href="favicon.ico" sizes="48x48"><link rel="icon" type="image/png" sizes="32x32" href="icons/favicon-32.png"><link rel="apple-touch-icon" href="icons/apple-touch-icon.png">
<link rel="stylesheet" href="install.css">
</head><body><main>
<h1>Restaurant POS · Install and update</h1>
<?php if ($done) { ?>
  <div class="card"><h2>Done. The software is installed.</h2>
  <p><b>Last step:</b> in the hosting panel open <b>Cron Jobs</b>, add this ONE line (every minute), and save:</p>
  <p><code><?= $h($in->cronLine()) ?></code></p>
  <p>Then open <a href="/staff/login">the sign-in page</a> and sign in with the email and password you just typed.</p>
  <p class="muted">This page is now locked. It is used only for updates, and only with the install key.</p></div>
<?php } elseif ($installed) { ?>
  <div class="card"><h2>Installed · version <?= $h($in->version()) ?></h2>
  <?php if ($result !== null) { ?><p class="<?= $result['ok'] ? 'ok' : 'bad' ?>"><b><?= $h($result['message']) ?></b></p><?php } ?>
  <?php if ($pending !== null) { ?>
    <p><b>An update from <?= $h($pending['from']) ?> to <?= $h($pending['to']) ?> is half done.</b> The site is in maintenance mode.
    Press <b>Finish update</b> to run the database step and bring the site back, or put the old files back.</p>
    <form method="post"><label for="k">Install key</label><input id="k" name="install_key" autocomplete="off" required>
    <?php if (isset($errors['install_key'])) { ?><p class="err"><?= $h($errors['install_key']) ?></p><?php } ?>
    <button type="submit" name="do" value="finish">Finish update</button><button type="submit" name="do" value="rollback" class="secondary">Put the old files back</button></form>
  <?php } else { ?>
    <?php if ($waitingZips !== []) { ?><p class="muted">Found an uploaded update: <code><?= $h(basename($waitingZips[0])) ?></code>. Press Update to put its files in place. A database backup and a file backup are made first.</p>
    <?php } else { ?><p class="muted">To update: upload the new release zip (do not extract it) to the same folder as this site, then press Update. With no zip waiting, Update only runs pending database changes.</p><?php } ?>
    <form method="post"><label for="k">Install key</label><input id="k" name="install_key" autocomplete="off" required>
    <?php if (isset($errors['install_key'])) { ?><p class="err"><?= $h($errors['install_key']) ?></p><?php } ?>
    <button type="submit" name="do" value="update">Update</button></form>
  <?php } ?>
  </div>
<?php } else { ?>
  <div class="card"><h2>1. Is the hosting ready?</h2><ul>
  <?php foreach ($in->requirements() as $r) { ?><li class="<?= $r['ok'] ? 'ok' : ($r['block'] ? 'bad' : 'muted') ?>"><?= $r['ok'] ? '✔' : ($r['block'] ? '✘' : '•') ?> <?= $h($r['label']) ?><?php if (! $r['ok']) { ?><br><small><?= $h($r['hint']) ?></small><?php } ?></li><?php } ?>
  </ul></div>
  <form method="post" class="card" autocomplete="off"><input type="hidden" name="do" value="install">
    <?php if (isset($errors['_'])) { ?><p class="bad"><b><?= $h($errors['_']) ?></b></p><?php } ?>
    <h2>2. Install key</h2><small>Open <code>INSTALL-KEY.txt</code> in the app folder (File Manager) and copy the text here.</small>
    <?= $field('install_key', 'Install key') ?>
    <h2>3. Database</h2><small>In the hosting panel make an empty database and a user with all privileges on it.</small>
    <?= $field('db_host', 'Host', 'text', 'localhost') ?><?= $field('db_name', 'Database name') ?><?= $field('db_user', 'Database user') ?><?= $field('db_pass', 'Database password', 'password') ?>
    <h2>4. Site address</h2><?= $field('app_url', 'Address (with https)', 'text', $guessUrl) ?>
    <h2>5. Super Admin</h2><small>This account approves restaurants and licences modules.</small>
    <?= $field('admin_email', 'Email', 'email') ?><?= $field('admin_password', 'Password (at least 15 characters)', 'password') ?><?= $field('admin_password2', 'Password again', 'password') ?>
    <button type="submit">Install</button>
  </form>
<?php } ?>
</main></body></html>
