<?php

namespace App\Console\Commands;

use App\Helpers\InactiveAccountRepair;
use App\Models\AdvanceInfo;
use Illuminate\Console\Command;

class RepairInactiveAccounts extends Command
{
    protected $signature = 'users:repair-inactive-accounts {--force : Run even if the one-time flag is already set}';

    protected $description = 'Deactivate NU25143, remove product history, and remove its personal 100 BV';

    public function handle(): int
    {
        if ($this->option('force')) {
            AdvanceInfo::whereIn('label', [
                'repair_nu25143_inactive_v1',
                'repair_nu25143_inactive_v2',
            ])->delete();
        }

        InactiveAccountRepair::runOnce();
        $this->info('Inactive account repair finished.');

        return self::SUCCESS;
    }
}
