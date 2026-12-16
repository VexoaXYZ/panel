<?php

/*
 * Keeps the translation files (lang/*.json) in one order, so two pull
 * requests that each add strings rarely touch the same lines.
 *
 *   php scripts/lang.php sort    Put every file in order.
 *   php scripts/lang.php check   Say which files are out of order (exit 1).
 *   php scripts/lang.php merge   Mid-merge, settle conflicts in these files:
 *                                both sides' strings are kept, and where the
 *                                two disagree about one, yours wins.
 *
 * The order is plain byte order of the English key, the same on every
 * machine and in every locale.
 */

/** @return list<string> */
function lang_files(string $root): array
{
    $files = glob($root.'/lang/*.json') ?: [];
    sort($files);

    return $files;
}

/**
 * @param  array<array-key, mixed>  $strings
 * @return array<array-key, mixed>
 */
function lang_sorted(array $strings): array
{
    // Keys that are whole numbers come back from JSON as integers: compare them as text too.
    uksort($strings, fn (int|string $a, int|string $b): int => strcmp((string) $a, (string) $b));

    return $strings;
}

/** @param  array<array-key, mixed>  $strings */
function lang_encode(array $strings): string
{
    return json_encode($strings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR)."\n";
}

/** @return array<array-key, mixed> */
function lang_decode(string $json): array
{
    return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
}

/**
 * The files that aren't written the way `sort` would write them.
 *
 * @return list<string>
 */
function lang_unsorted(string $root): array
{
    return array_values(array_filter(
        lang_files($root),
        fn (string $file): bool => file_get_contents($file) !== lang_encode(lang_sorted(lang_decode((string) file_get_contents($file)))),
    ));
}

if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__) {
    $root = dirname(__DIR__);
    $command = $argv[1] ?? 'check';

    if ($command === 'sort') {
        foreach (lang_unsorted($root) as $file) {
            file_put_contents($file, lang_encode(lang_sorted(lang_decode((string) file_get_contents($file)))));
            echo 'Sorted lang/'.basename($file)."\n";
        }
        exit(0);
    }

    if ($command === 'check') {
        $unsorted = lang_unsorted($root);
        foreach ($unsorted as $file) {
            echo 'lang/'.basename($file)." is out of order.\n";
        }
        if ($unsorted !== []) {
            echo "Run: composer lang:sort\n";
        }
        exit($unsorted === [] ? 0 : 1);
    }

    if ($command === 'merge') {
        chdir($root);
        $settled = 0;
        foreach (lang_files($root) as $file) {
            $path = 'lang/'.basename($file);
            // Stage 2 is your side of the merge, stage 3 the side coming in. Neither exists unless the file conflicts.
            $sides = [];
            foreach ([3, 2] as $stage) {
                $json = shell_exec('git show '.escapeshellarg(":$stage:$path").' 2>/dev/null');
                if (! is_string($json) || $json === '') {
                    continue 2;
                }
                $sides[] = lang_decode($json);
            }
            // Later wins in array_replace, and yours is last.
            file_put_contents($file, lang_encode(lang_sorted(array_replace(...$sides))));
            passthru('git add '.escapeshellarg($path));
            echo "Settled $path\n";
            $settled++;
        }
        echo $settled === 0 ? "No translation file is in conflict.\n" : '';
        exit(0);
    }

    fwrite(STDERR, "Usage: php scripts/lang.php sort|check|merge\n");
    exit(2);
}
