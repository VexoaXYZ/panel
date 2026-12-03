<?php

namespace App\Console\Commands;

use App\Support\Deploys\Autoscaler;
use Illuminate\Console\Command;

class AutoscaleApps extends Command
{
    protected $signature = 'apps:autoscale';

    protected $description = 'Scale apps with auto-scaling on up or down to the copies their CPU needs, within their limits';

    public function handle(Autoscaler $autoscaler): int
    {
        $done = $autoscaler->run();
        $this->info("Scaled {$done['up']} app(s) up and {$done['down']} down; {$done['held']} held steady.");

        return self::SUCCESS;
    }
}
