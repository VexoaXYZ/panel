<?php

namespace App\Support\Updates;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * When the server backs the install up, and how many backups it keeps. The
 * panel only keeps the choice: serveros-panel on the server reads it with
 * panel:backup-schedule and writes its cron from it.
 */
final class PanelBackups
{
    public const TIME = '03:17';

    public const KEEP = 14;

    /** @return array{frequency: 'daily'|'weekly', time: string, weekday: int, keep: int} */
    public static function settings(): array
    {
        $row = DB::table('install_identity')->where('id', 1)->first(['backup_time', 'backup_weekday', 'backup_keep']);
        $time = is_string($row->backup_time ?? null) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $row->backup_time) === 1 ? $row->backup_time : self::TIME;
        $weekday = is_numeric($row->backup_weekday ?? null) ? (int) $row->backup_weekday : null;
        $keep = is_numeric($row->backup_keep ?? null) ? (int) $row->backup_keep : self::KEEP;

        return [
            'frequency' => $weekday === null ? 'daily' : 'weekly',
            'time' => $time,
            'weekday' => $weekday ?? 0,
            'keep' => max(1, min(365, $keep)),
        ];
    }

    /** @param array{frequency: string, time: string, weekday?: int|null, keep: int} $settings */
    public static function save(array $settings): void
    {
        DB::table('install_identity')->insertOrIgnore(['id' => 1, 'install_id' => (string) Str::uuid(), 'created_at' => now()]);
        DB::table('install_identity')->where('id', 1)->update([
            'backup_time' => $settings['time'],
            'backup_weekday' => $settings['frequency'] === 'weekly' ? (int) ($settings['weekday'] ?? 0) : null,
            'backup_keep' => $settings['keep'],
        ]);
    }

    /** What serveros-panel reads: "minute hour weekday keep", the weekday a cron field. */
    public static function forServer(): string
    {
        $settings = self::settings();
        [$hour, $minute] = array_map('intval', explode(':', $settings['time']));

        return sprintf('%d %d %s %d', $minute, $hour, $settings['frequency'] === 'weekly' ? (string) $settings['weekday'] : '*', $settings['keep']);
    }

    /** @return array{frequency: 'daily'|'weekly', time: string, weekday: int, keep: int, updater: bool} */
    public static function props(): array
    {
        return self::settings() + ['updater' => PanelUpdates::updaterSeen()];
    }
}
