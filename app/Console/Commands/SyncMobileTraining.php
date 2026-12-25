<?php

namespace App\Console\Commands;

use App\Services\MobileTrainingMonitor;
use Illuminate\Console\Command;

class SyncMobileTraining extends Command
{
    protected $signature = 'mobile-training:sync';

    protected $description = 'Read the state of the mobile training from its GPU machine';

    public function handle(MobileTrainingMonitor $monitor): int
    {
        $snapshot = $monitor->sync();
        if ($snapshot['problem']) {
            $this->error($snapshot['problem']);

            return self::FAILURE;
        }
        $this->info($snapshot['machine']['running'] ? "Read at {$snapshot['feed_at']}" : 'The machine is off.');

        return self::SUCCESS;
    }
}
