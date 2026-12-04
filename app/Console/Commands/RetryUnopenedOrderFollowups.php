<?php

namespace App\Console\Commands;

use App\Services\OrderFollowup;
use Illuminate\Console\Command;

class RetryUnopenedOrderFollowups extends Command
{
    protected $signature = 'orders:retry-unopened-followups';

    protected $description = 'Return orders with a due sales follow-up to the new-order queue';

    public function handle(OrderFollowup $followup): int
    {
        $this->info($followup->requeueDue().' order(s) returned to the new queue.');

        return self::SUCCESS;
    }
}
