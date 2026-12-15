<?php

// Rewrites docs/ui-lock.json from the files listed in it. Run only when a PR is meant to change a locked screen:
//   php bin/ui-lock.php
$path = dirname(__DIR__).'/docs/ui-lock.json';
$lock = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
foreach ($lock['screens'] as $name => $screen) {
    foreach ($screen['files'] as $file => $hash) {
        $lock['screens'][$name]['files'][$file] = hash_file('sha256', dirname(__DIR__).'/'.$file);
    }
}
file_put_contents($path, json_encode($lock, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
echo "Updated docs/ui-lock.json\n";
