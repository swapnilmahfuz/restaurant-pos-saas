<?php

/*
 * Builds public/css/dark.css, the dark colours of the staff screens, from the light stylesheets.
 *
 * Every rule of the staff stylesheets that sets a colour is repeated under html[data-theme="dark"] with the colour
 * turned into a dark-theme colour (surfaces dark, text light, borders softer, brand colours kept readable). The light
 * files are never edited, so locked screens keep their hashes. Everything is inside @media screen: printing stays light.
 * Run: php bin/make-dark.php   (and commit the result). A test fails if dark.css is out of date.
 */

$root = dirname(__DIR__);
$skip = ['shop.css', 'landing.css', 'install.css', 'guest.css', 'dark.css', 'pos-slips.css'];
$files = array_merge([$root.'/public/app.css'], glob($root.'/public/css/*.css'));
$files = array_values(array_filter($files, fn ($f) => ! in_array(basename($f), $skip, true)));

function hexToRgb(string $hex): array
{
    $hex = ltrim($hex, '#');
    if (strlen($hex) === 3 || strlen($hex) === 4) {
        $hex = implode('', array_map(fn ($c) => $c.$c, str_split($hex)));
    }

    return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)), strlen($hex) === 8 ? round(hexdec(substr($hex, 6, 2)) / 255, 3) : null];
}

function rgbToHsl(float $r, float $g, float $b): array
{
    $r /= 255;
    $g /= 255;
    $b /= 255;
    $max = max($r, $g, $b);
    $min = min($r, $g, $b);
    $l = ($max + $min) / 2;
    if ($max === $min) {
        return [0.0, 0.0, $l];
    }
    $d = $max - $min;
    $s = $l > 0.5 ? $d / (2 - $max - $min) : $d / ($max + $min);
    $h = match ($max) {
        $r => ($g - $b) / $d + ($g < $b ? 6 : 0),
        $g => ($b - $r) / $d + 2,
        default => ($r - $g) / $d + 4,
    };

    return [$h / 6, $s, $l];
}

function hslToRgb(float $h, float $s, float $l): array
{
    if ($s == 0) {
        return [round($l * 255), round($l * 255), round($l * 255)];
    }
    $q = $l < 0.5 ? $l * (1 + $s) : $l + $s - $l * $s;
    $p = 2 * $l - $q;
    $f = function (float $t) use ($p, $q) {
        $t = $t < 0 ? $t + 1 : ($t > 1 ? $t - 1 : $t);

        return $t < 1 / 6 ? $p + ($q - $p) * 6 * $t : ($t < 1 / 2 ? $q : ($t < 2 / 3 ? $p + ($q - $p) * (2 / 3 - $t) * 6 : $p));
    };

    return [round($f($h + 1 / 3) * 255), round($f($h) * 255), round($f($h - 1 / 3) * 255)];
}

/** One colour for one role: bg (surfaces), fg (text, icons) or line (borders). */
function darken(array $rgba, string $role): string
{
    [$r, $g, $b, $a] = $rgba;
    [$h, $s, $l] = rgbToHsl($r, $g, $b);
    if ($role === 'bg') {
        if ($l >= 0.72) {
            $l = 0.12 + (1 - $l) * 0.6;
            $s = min($s, 0.35);
        } elseif ($l < 0.2) {
            $l = max($l, 0.1);
        }                                                   // mid-tone surfaces (buttons, badges) keep their colour
    } elseif ($role === 'line') {
        if ($l >= 0.7) {
            $l = 0.12 + (1 - $l) * 0.75;
            $s = min($s, 0.3);
        } elseif ($l < 0.45) {
            $l = 0.9 - $l * 0.6;
        }
    } else {
        if ($l < 0.5) {
            $l = 0.93 - $l * 0.5;
        } elseif ($l < 0.8) {
            $l = max($l, 0.7);
        }                                                   // light text on coloured buttons stays light
        if ($l > 0.6 && $s > 0.5) {
            $s = 0.55;
        }
    }
    [$nr, $ng, $nb] = hslToRgb($h, $s, min(1, max(0, $l)));
    if ($a !== null && $a < 1) {
        return sprintf('rgba(%d,%d,%d,%s)', $nr, $ng, $nb, rtrim(rtrim(number_format($a, 3, '.', ''), '0'), '.'));
    }

    return sprintf('#%02x%02x%02x', $nr, $ng, $nb);
}

function recolor(string $value, string $role): string
{
    $named = ['white' => '#ffffff', 'black' => '#000000'];
    $value = preg_replace_callback('/(?<![\w-])(white|black)(?![\w-])/i', fn ($m) => $named[strtolower($m[1])], $value);
    $value = preg_replace_callback('/rgba?\(\s*(\d+)\s*[, ]\s*(\d+)\s*[, ]\s*(\d+)\s*(?:[,\/]\s*([\d.]+%?)\s*)?\)/i', function ($m) use ($role) {
        $a = isset($m[4]) ? (str_ends_with($m[4], '%') ? (float) $m[4] / 100 : (float) $m[4]) : null;

        return darken([(int) $m[1], (int) $m[2], (int) $m[3], $a], $role);
    }, $value);

    return preg_replace_callback('/#([0-9a-fA-F]{8}|[0-9a-fA-F]{6}|[0-9a-fA-F]{3,4})\b/', fn ($m) => darken(hexToRgb($m[0]), $role), $value);
}

function roleFor(string $prop): ?string
{
    $prop = strtolower($prop);
    if ($prop === 'color' || $prop === 'fill' || $prop === 'stroke' || $prop === 'caret-color' || $prop === 'accent-color' || str_starts_with($prop, 'text-decoration') || str_starts_with($prop, '-webkit-text')) {
        return 'fg';
    }
    if (str_starts_with($prop, 'background')) {
        return 'bg';
    }
    if (str_starts_with($prop, 'border') || str_starts_with($prop, 'outline') || $prop === 'column-rule') {
        return 'line';
    }
    if (str_starts_with($prop, '--')) {
        return preg_match('/line|border/', $prop) ? 'line' : (preg_match('/ink|text|soft|muted|accent|brand|danger|ok|warn|green|red/', $prop) && ! preg_match('/bg|soft-bg|peach/', $prop) ? 'fg' : 'bg');
    }

    return null;
}

/** @return list<string> the declarations of a block body, split on ; outside brackets and quotes */
function declarations(string $body): array
{
    $out = [];
    $depth = 0;
    $quote = '';
    $buf = '';
    foreach (str_split($body) as $ch) {
        if ($quote !== '') {
            $buf .= $ch;
            $quote = $ch === $quote ? '' : $quote;

            continue;
        }
        if ($ch === '"' || $ch === "'") {
            $quote = $ch;
        } elseif ($ch === '(') {
            $depth++;
        } elseif ($ch === ')') {
            $depth--;
        } elseif ($ch === ';' && $depth === 0) {
            $out[] = $buf;
            $buf = '';

            continue;
        }
        $buf .= $ch;
    }
    if (trim($buf) !== '') {
        $out[] = $buf;
    }

    return $out;
}

/** @return list<array{0:string,1:string}> prelude and body of each top-level block */
function blocks(string $css): array
{
    $css = preg_replace('#/\*.*?\*/#s', '', $css);
    $out = [];
    $depth = 0;
    $start = 0;
    $prelude = '';
    $len = strlen($css);
    for ($i = 0; $i < $len; $i++) {
        $ch = $css[$i];
        if ($ch === '{') {
            if ($depth === 0) {
                $prelude = trim(substr($css, $start, $i - $start));
                $bodyStart = $i + 1;
            }
            $depth++;
        } elseif ($ch === '}') {
            $depth--;
            if ($depth === 0) {
                $out[] = [$prelude, substr($css, $bodyStart, $i - $bodyStart)];
                $start = $i + 1;
            }
        } elseif ($ch === ';' && $depth === 0) {
            $start = $i + 1;                                    // @import and @charset
        }
    }

    return $out;
}

function prefix(string $selectors): string
{
    $parts = [];
    $depth = 0;
    $buf = '';
    foreach (str_split($selectors) as $ch) {
        if ($ch === '(' || $ch === '[') {
            $depth++;
        } elseif ($ch === ')' || $ch === ']') {
            $depth--;
        }
        if ($ch === ',' && $depth === 0) {
            $parts[] = $buf;
            $buf = '';

            continue;
        }
        $buf .= $ch;
    }
    $parts[] = $buf;
    $dark = 'html[data-theme="dark"]';

    return implode(",\n", array_map(function ($sel) use ($dark) {
        $sel = trim($sel);
        if (preg_match('/^(:root|html)(?![\w-])(.*)$/s', $sel, $m)) {
            return $dark.$m[2];
        }

        return $dark.' '.$sel;
    }, $parts));
}

function convert(array $blocks, int $indent = 0): string
{
    $out = '';
    $pad = str_repeat('    ', $indent);
    foreach ($blocks as [$prelude, $body]) {
        if (preg_match('/^@(keyframes|-webkit-keyframes|font-face|page|property|counter-style)/i', $prelude)) {
            continue;
        }
        if (preg_match('/^@(media|supports|container|layer)/i', $prelude)) {
            if (preg_match('/print/i', $prelude)) {
                continue;
            }
            $inner = convert(blocks($body), $indent + 1);
            if ($inner !== '') {
                $out .= $pad.$prelude." {\n".$inner.$pad."}\n";
            }

            continue;
        }
        if (trim($prelude) === ':root' || str_starts_with(trim($prelude), 'html[data-accent')) {
            continue;                                           // the base palette is written by hand above
        }
        $kept = [];
        foreach (declarations($body) as $declaration) {
            if (! str_contains($declaration, ':')) {
                continue;
            }
            [$prop, $value] = array_map('trim', explode(':', $declaration, 2));
            $role = roleFor($prop);
            if ($role === null || ! preg_match('/#[0-9a-fA-F]{3,8}\b|rgba?\(|(?<![\w-])(white|black)(?![\w-])/i', $value)) {
                continue;
            }
            $new = recolor($value, $role);
            if ($new !== $value) {
                $kept[] = $prop.': '.$new;
            }
        }
        if ($kept !== []) {
            $out .= $pad.str_replace("\n", "\n".$pad, prefix($prelude))." {\n".$pad.'    '.implode(";\n".$pad.'    ', $kept).";\n".$pad."}\n";
        }
    }

    return $out;
}

$base = <<<'CSS'
html[data-theme="dark"] {
    color-scheme: dark;
    --ink: #f0e8e2;
    --muted: #a79c94;
    --line: #3a312b;
    --bg: #161210;
    --card: #211b18;
    --brand: #a85d40;
    --brand-dark: #e8a283;
    --brand-soft: #37271f;
    --accent: #dca15c;
    --danger: #f2837a;
    --shadow: 0 1px 2px rgba(0, 0, 0, .4), 0 6px 20px rgba(0, 0, 0, .35);
}
html[data-theme="dark"][data-accent="clay"] { --brand: #A85D40; --brand-dark: #E8A283; --brand-soft: #37271F; }
html[data-theme="dark"][data-accent="rose"] { --brand: #C4465A; --brand-dark: #F08C9A; --brand-soft: #3A1D22; }
html[data-theme="dark"][data-accent="navy"] { --brand: #4A7FC4; --brand-dark: #9BBCEA; --brand-soft: #1D2A3D; }
html[data-theme="dark"][data-accent="green"] { --brand: #2F9A73; --brand-dark: #7FD8B2; --brand-soft: #173326; }
html[data-theme="dark"][data-accent="purple"] { --brand: #9068C8; --brand-dark: #C6A8EE; --brand-soft: #2A2038; }
html[data-theme="dark"][data-accent="orange"] { --brand: #D9792A; --brand-dark: #F2B27A; --brand-soft: #3A2614; }
html[data-theme="dark"][data-accent="teal"] { --brand: #1F9AA2; --brand-dark: #7FD3D8; --brand-soft: #143335; }
html[data-theme="dark"][data-accent="slate"] { --brand: #6A7B8C; --brand-dark: #B4C0CC; --brand-soft: #242B32; }
html[data-theme="dark"] input, html[data-theme="dark"] select, html[data-theme="dark"] textarea { background-color: #1a1512; color: var(--ink); border-color: var(--line); }
html[data-theme="dark"] ::placeholder { color: var(--muted); opacity: 1; }
html[data-theme="dark"] a { color: #e8a283; }

CSS;

$css = "/* Generated by bin/make-dark.php from the light stylesheets. Do not edit by hand. */\n@media screen {\n";
$css .= preg_replace('/^/m', '    ', rtrim($base))."\n";
foreach ($files as $file) {
    $converted = convert(blocks((string) file_get_contents($file)), 1);
    if ($converted !== '') {
        $css .= '    /* '.str_replace($root.'/', '', $file)." */\n".$converted;
    }
}
$css .= "}\n";

$target = $root.'/public/css/dark.css';
if (in_array('--check', $argv, true)) {
    exit(is_file($target) && file_get_contents($target) === $css ? 0 : 1);
}
file_put_contents($target, $css);
fwrite(STDOUT, 'dark.css: '.strlen($css)." bytes\n");
