<?php

namespace App\Console\Commands;

use App\Support\Imports\Dokploy\DokployHandoff;
use Illuminate\Console\Command;

class WatchImportHandoffs extends Command
{
    protected $signature = 'imports:watch-handoffs';

    protected $description = 'Hand ports 80 and 443 back to Dokploy’s Traefik for any handoff that stalled once Traefik may have stopped, or once its machine is back';

    public function handle(DokployHandoff $handoff): int
    {
        $acted = $handoff->watch();
        $this->info("Acted on {$acted} stalled ".($acted === 1 ? 'handoff' : 'handoffs').'.');

        return self::SUCCESS;
    }
}
