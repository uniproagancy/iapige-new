<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\SmsMarketingConsent;
use Illuminate\Console\Command;

/** Internal support operation; there is no public phone-based withdrawal endpoint. */
class WithdrawSmsMarketingConsent extends Command
{
    protected $signature = 'sms-marketing:withdraw {phone : Number from the explicit support withdrawal request} {--actor= : Existing administrator account ID}';

    protected $description = 'Record an SMS marketing withdrawal requested through support; never sends messages';

    public function handle(SmsMarketingConsent $consents): int
    {
        $id = (string) $this->option('actor');
        $actor = preg_match('/\A[1-9][0-9]*\z/D', $id) === 1 ? User::find($id) : null;
        if (! $actor?->isAdmin()) {
            $this->error('An existing administrator account is required.');

            return self::FAILURE;
        }
        if (! $consents->available()) {
            $this->error('SMS consent storage is unavailable.');

            return self::FAILURE;
        }
        if (! $consents->withdrawForSupport((string) $this->argument('phone'), $actor)) {
            $this->error('No SMS consent record matches this number.');

            return self::FAILURE;
        }
        $this->info('The SMS marketing withdrawal has been recorded. No message was sent.');

        return self::SUCCESS;
    }
}
