<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Read-only consistency checks to run after restoring a backup into a spare database. It changes nothing. */
class VerifyRestore extends Command
{
    protected $signature = 'ops:verify-restore';

    protected $description = 'Read-only consistency checks to run after a backup restore test';

    public function handle(): int
    {
        $checks = [
            'Expenses paid more than their amount' => DB::table('expenses')->whereColumn('paid_minor', '>', 'amount_minor')->count(),
            'Payroll lines paid more than net pay' => DB::table('payroll_lines')->whereColumn('paid_minor', '>', 'net_minor')->count(),
            'Advances recovered more than given' => DB::table('employee_advances')->whereColumn('recovered_minor', '>', 'amount_minor')->count(),
            'Purchase receipts without an expense' => DB::table('purchase_receipts')->whereNull('expense_id')->count(),
            'Settled bills without a settlement total' => DB::table('pos_bills')->where('status', 'settled')->whereNull('settled_total_minor')->count(),
            'Integrations enabled with unapproved paid cost' => DB::table('integrations')->where('status', 'enabled')->where('is_paid', true)->whereNull('cost_approved_at')->count(),
        ];
        $failed = false;
        foreach ($checks as $label => $count) {
            $this->line(($count === 0 ? 'ok    ' : 'FAIL  ').$label.($count ? " ({$count})" : ''));
            $failed = $failed || $count > 0;
        }
        $this->line('Migrations applied: '.DB::table('migrations')->count());
        $this->line('Restaurants: '.DB::table('restaurants')->count().', staff: '.DB::table('staff')->count().', bills: '.DB::table('pos_bills')->count());

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
