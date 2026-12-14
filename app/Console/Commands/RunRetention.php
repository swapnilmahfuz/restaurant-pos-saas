<?php

namespace App\Console\Commands;

use App\Domain\Retention\Retention;
use Illuminate\Console\Command;

/** Daily housekeeping: anonymise customers inactive for two years and delete expired trial data. */
class RunRetention extends Command
{
    protected $signature = 'ops:retention';

    protected $description = 'Anonymise customers with no visit for two years and delete trial data past its retention days';

    public function handle(): int
    {
        $this->line('Customers anonymised: '.Retention::anonymiseCustomers());
        $this->line('Trials deleted: '.Retention::purgeTrials());

        return self::SUCCESS;
    }
}
