<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backups', function (Blueprint $table) {
            // A failed run that may have left a snapshot on the machine: one
            // refused, or failing before its snapshot, left nothing to count.
            $table->boolean('failed_after_snapshot')->default(false)->after('state');
        });

        DB::table('backups')->where('state', 'failed')->whereNotNull('daemon_job_id')->orderBy('id')
            ->chunkById(500, function ($backups) {
                $jobs = DB::table('daemon_jobs')->whereIn('id', $backups->pluck('daemon_job_id'))->get(['id', 'state', 'error'])->keyBy('id');
                $after = $backups->filter(function ($backup) use ($jobs) {
                    $job = $jobs->get($backup->daemon_job_id);
                    $phase = $job === null ? null : (json_decode((string) $job->error, true)['phase'] ?? null);

                    // Without its job there's no telling, so it counts.
                    return $job === null || ($job->state !== 'refused' && ! in_array($phase, ['queue', 'backup', 'prepare', 'disk', 'dump', 'checksum'], true));
                });
                DB::table('backups')->whereIn('id', $after->pluck('id'))->update(['failed_after_snapshot' => true]);
            });
    }

    public function down(): void
    {
        Schema::table('backups', function (Blueprint $table) {
            $table->dropColumn('failed_after_snapshot');
        });
    }
};
