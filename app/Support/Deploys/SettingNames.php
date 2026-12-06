<?php

namespace App\Support\Deploys;

/**
 * An app's settings are for the app's own container. A few names mean
 * something to every program that starts with them set, the machine's own
 * tools included: the loader (LD_PRELOAD and the rest of LD_*), the C
 * library's lookup paths, the system bus address and the shell's start-up
 * file. Those are never saved as settings and never sent to a machine,
 * whatever an older deploy still holds.
 *
 * Names a container's own runtime reads (NODE_OPTIONS, PYTHONPATH,
 * RUBYOPT, PATH and the like) are settings like any other.
 */
final class SettingNames
{
    private const string REFUSED = '/^(LD_.*|GCONV_PATH|GLIBC_TUNABLES|MALLOC_TRACE|LOCPATH|NLSPATH|HOSTALIASES|RES_OPTIONS|LOCALDOMAIN|RESOLV_HOST_CONF|TZDIR|GETCONF_DIR|NIS_PATH|DBUS_.*|SYSTEMD_.*|BASH_ENV|BASHOPTS|SHELLOPTS|PS4|IFS)$/';

    public static function refused(mixed $name): bool
    {
        return is_string($name) && preg_match(self::REFUSED, $name) === 1;
    }

    public static function reason(string $name): string
    {
        return "{$name} can’t be an app setting: it changes how every program started with it runs, not only your app. If the app needs it, set it in the Dockerfile.";
    }

    /**
     * The first name that can't be a setting, or null.
     *
     * @param  iterable<mixed>  $names
     */
    public static function firstRefused(iterable $names): ?string
    {
        foreach ($names as $name) {
            if (self::refused($name)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * A job as it goes to a machine: the same, without those names in its
     * settings or its build's.
     *
     * @param  array<array-key, mixed>  $job
     * @return array<array-key, mixed>
     */
    public static function strip(array $job): array
    {
        if (isset($job['env'])) {
            $job['env'] = self::without($job['env']);
        }
        if (is_array($job['build'] ?? null) && isset($job['build']['args'])) {
            // Kept even when empty: a build with no args list reads as one from before build settings.
            $args = self::without($job['build']['args']);
            $job['build']['args'] = $args === [] ? (object) [] : $args;
        }

        return $job;
    }

    private static function without(mixed $map): mixed
    {
        $object = is_object($map);
        $map = $object ? (array) $map : $map;
        if (! is_array($map)) {
            return $map;
        }
        $kept = array_filter($map, fn (string|int $name) => ! self::refused((string) $name), ARRAY_FILTER_USE_KEY);

        return $object ? (object) $kept : $kept;
    }
}
