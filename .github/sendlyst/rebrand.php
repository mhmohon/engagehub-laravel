<?php

/*
 * Turns an exported copy of this package into its Sendlyst twin, in place:
 *
 *     php .github/sendlyst/rebrand.php <dir>
 *
 * Everything a developer types is renamed: composer and npm names, namespaces, classes,
 * facade, config file and keys, env prefix, artisan commands, publish tags, the command
 * route. The wire protocol is left alone so one server speaks to both packages:
 * the EngageHub-* headers (also as HTTP_ENGAGEHUB_*), the User-Agent ("engagehub-php/…", "engagehub-laravel/…"),
 * and API keys (eh_live_…).
 *
 * Exits 1 if any "engagehub" survives outside the protected strings.
 */

if ($argc !== 2 || ! is_dir($argv[1])) {
    fwrite(STDERR, "Usage: php rebrand.php <dir>\n");
    exit(2);
}

$root = rtrim(realpath($argv[1]), '/');

// Wire protocol: kept byte for byte. Longest first.
$protected = [
    'X-EngageHub-',
    'HTTP_ENGAGEHUB_',
    'EngageHub-Signature',
    'EngageHub-Command-Url',
    'EngageHub-Timestamp',
    "'engagehub-laravel/'",
    "'engagehub-php/'",
];

// Order matters: specific forms before the general ones.
$renames = [
    'an EngageHub' => 'a Sendlyst',
    'An EngageHub' => 'A Sendlyst',
    'EngageHub' => 'Sendlyst',
    'Engagehub' => 'Sendlyst',
    'engageHub' => 'sendlyst',
    'ENGAGEHUB' => 'SENDLYST',
    'engagehub' => 'sendlyst',
];

$rebrand = function (string $text) use ($protected, $renames): string {
    $keep = [];
    foreach ($protected as $i => $literal) {
        $keep["\u{E000}{$i}\u{E000}"] = $literal;
    }
    $text = strtr($text, array_flip($keep));
    $text = strtr($text, $renames);

    return strtr($text, $keep);
};

$files = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST,
);

$leaks = [];

foreach ($files as $file) {
    $path = $file->getPathname();
    $relative = substr($path, strlen($root) + 1);

    if (str_starts_with($relative, '.git/') || $relative === '.git') {
        continue;
    }

    if ($file->isFile()) {
        $text = file_get_contents($path);
        if (! str_contains($text, "\0")) {
            $new = $rebrand($text);
            if ($new !== $text) {
                file_put_contents($path, $new);
            }

            $left = $new;
            foreach ($protected as $literal) {
                $left = str_replace($literal, '', $left);
            }
            if (stripos($left, 'engagehub') !== false) {
                $leaks[] = $relative;
            }
        }
    }

    // Children are visited first, so renaming this entry never breaks a later path.
    $name = basename($path);
    $newName = $rebrand($name);
    if ($newName !== $name) {
        rename($path, dirname($path).'/'.$newName);
    }
}

if ($leaks !== []) {
    fwrite(STDERR, "\"engagehub\" left in:\n  ".implode("\n  ", $leaks)."\n");
    exit(1);
}

echo "Rebranded {$root}\n";
