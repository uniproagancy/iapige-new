<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\SmsMarketing\ManualTest;
use Illuminate\Console\Command;

class SmsMarketingConsentCounts extends Command
{
    protected $signature = 'sms-marketing:counts {--actor= : Existing administrator ID}';

    protected $description = 'Read SMS consent/test counts without listing personal data or sending messages';

    public function handle(ManualTest $tests): int
    {
        $id = (string) $this->option('actor');
        $actor = preg_match('/\A[1-9][0-9]*\z/D', $id) === 1 ? User::find($id) : null;
        if (! $actor?->isAdmin()) {
            $this->error('An existing administrator is required.');

            return self::FAILURE;
        }
        $counts = $tests->counts($actor);
        $this->line(json_encode($counts, JSON_THROW_ON_ERROR));

        return $counts['available'] ? self::SUCCESS : self::FAILURE;
    }
}
