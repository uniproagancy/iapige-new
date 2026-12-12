<?php

namespace App\Console\Commands;

use App\Services\SalesChat\LeadWorkflow;
use Illuminate\Console\Command;

class RequeueChatLeadFollowups extends Command
{
    protected $signature = 'chat-leads:requeue-due';

    protected $description = 'Requeue due chat inquiries without creating orders.';

    public function handle(LeadWorkflow $workflow): int
    {
        $this->info(__('chat_lead_work.command_result', ['count' => $workflow->requeueDue()]));

        return self::SUCCESS;
    }
}
