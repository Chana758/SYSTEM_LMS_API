<?php

namespace App\Console\Commands;

use App\Services\OverdueFineService;
use Illuminate\Console\Command;

/** 05/12: charge / grow the overdue fine of every book that is still out after its due date. */
class AccrueOverdueFines extends Command
{
    protected $signature = 'fines:accrue-overdue';

    protected $description = 'Create or update the unpaid overdue fine of every late loan';

    public function handle(OverdueFineService $service): int
    {
        $count = $service->accrueAll();
        $this->info("Overdue fines up to date: {$count}");

        return self::SUCCESS;
    }
}
