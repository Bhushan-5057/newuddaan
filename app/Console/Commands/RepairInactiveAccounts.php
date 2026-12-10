<?php

namespace App\Console\Commands;

use App\Helpers\InactiveAccountRepair;
use App\Models\AdvanceInfo;
use Illuminate\Console\Command;

class RepairInactiveAccounts extends Command
{
    protected $signature = 'users:repair-inactive-accounts {--force : Run even if the one-time flag is already set}';

    protected $description = 'Deactivate NU25143, remove its product history, and keep BV unchanged';

    public function handle(): int
    {
        if ($this->option('force')) {
            AdvanceInfo::where('label', 'repair_nu25143_inactive_v1')->delete();
        }

        InactiveAccountRepair::runOnce();
        $this->info('Inactive account repair finished.');

        return self::SUCCESS;
    }
}
