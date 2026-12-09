<?php

namespace App\Console\Commands;

use App\Support\Deploys\ElasticNodes;
use App\Support\Deploys\LoadBalancing\AppLoadBalancing;
use Illuminate\Console\Command;
use Throwable;

/**
 * Looks after what apps pay for at cloud providers: load balancers whose
 * removal failed are taken down again, and cloud workers move on (joining,
 * warm standby, idle teardown, and deleting the servers of those that never
 * came up or whose app went). It runs whether or not a daemon release that
 * scales apps is out, so nothing is left running and billed untracked.
 */
class CleanUpAppCloud extends Command
{
    protected $signature = 'apps:cloud-cleanup';

    protected $description = 'Take down app load balancers whose removal failed, and move cloud workers on, deleting the servers of ones that are done';

    public function handle(AppLoadBalancing $loadBalancing, ElasticNodes $elastic): int
    {
        $removed = 0;
        $workers = ['provisioned' => 0, 'ready' => 0, 'terminated' => 0];
        try {
            $removed = $loadBalancing->retryRemovals();
        } catch (Throwable $e) {
            report($e);
        }
        try {
            $workers = $elastic->reconcileAll();
        } catch (Throwable $e) {
            report($e);
        }
        $this->info("Removed {$removed} load balancer(s); cloud workers: {$workers['provisioned']} added, {$workers['ready']} ready, {$workers['terminated']} deleted.");

        return self::SUCCESS;
    }
}
