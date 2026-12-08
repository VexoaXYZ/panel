<?php

use Symfony\Component\Finder\Finder;

test('every package the app uses is one a production install has, not only one a development package brings', function () {
    $installed = json_decode((string) file_get_contents(base_path('vendor/composer/installed.json')), true);
    // The self-hosted image installs with --no-dev: these packages aren't there.
    $devOnly = array_flip($installed['dev-package-names'] ?? []);
    $prefixes = [];
    foreach ($installed['packages'] as $package) {
        foreach (array_keys($package['autoload']['psr-4'] ?? []) as $prefix) {
            $prefixes[$prefix] = $package['name'];
        }
    }
    // Longest first, so a namespace goes to the package that owns it, not one owning its parent.
    uksort($prefixes, fn (string $a, string $b) => strlen($b) <=> strlen($a));
    // The app's own namespaces are its own, whichever package happens to use the same ones (Pint's code is in App\ too).
    $own = array_keys(json_decode((string) file_get_contents(base_path('composer.json')), true)['autoload']['psr-4'] ?? []);

    $missing = [];
    foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
        preg_match_all('/^use\s+([A-Za-z0-9_\\\\]+)/m', $file->getContents(), $uses);
        foreach ($uses[1] as $class) {
            if (array_filter($own, fn (string $prefix) => str_starts_with($class.'\\', $prefix)) !== []) {
                continue;
            }
            foreach ($prefixes as $prefix => $package) {
                if (str_starts_with($class.'\\', $prefix)) {
                    if (isset($devOnly[$package])) {
                        $missing[$package][] = $file->getRelativePathname();
                    }
                    break;
                }
            }
        }
    }

    expect(array_map(fn (array $files) => array_values(array_unique($files)), $missing))->toBe([]);
});
