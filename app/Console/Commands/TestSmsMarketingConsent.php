<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\SmsMarketing\ManualTest;
use Illuminate\Console\Command;

class TestSmsMarketingConsent extends Command
{
    protected $signature = 'sms-marketing:test {phone : Exactly one explicitly authorized own mobile number} {--actor= : Existing administrator ID} {--owner-test-opt-in : Explicit phone-specific owner-test consent, isolated from public subscriptions} {--send : Perform the single reviewed test; otherwise read-only preflight}';

    protected $description = 'Preflight or send one owner-authorized SMS test; no automatic messages or campaigns';

    public function handle(ManualTest $tests): int
    {
        $id = (string) $this->option('actor');
        $actor = preg_match('/\A[1-9][0-9]*\z/D', $id) === 1 ? User::find($id) : null;
        if (! $actor?->isAdmin()) {
            $this->error('An existing administrator is required.');

            return self::FAILURE;
        }
        $ownerOptIn = (bool) $this->option('owner-test-opt-in');
        if ($this->option('send') && ! $ownerOptIn) {
            $this->error('Sending requires explicit phone-specific --owner-test-opt-in authorization.');

            return self::FAILURE;
        }
        try {
            $result = $this->option('send')
                ? $tests->send((string) $this->argument('phone'), $actor, $ownerOptIn)
                : $tests->inspect((string) $this->argument('phone'), $actor, $ownerOptIn);
        } catch (\Throwable) {
            $this->error('The SMS test could not be completed. No automatic retry will occur.');

            return self::FAILURE;
        }
        // Never echo the destination, bearer link, message body or provider credentials.
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));
        if (! $this->option('send')) {
            $this->line('Read-only preflight; no consent was recorded and no SMS was sent.');
        } elseif (($result['state'] ?? null) === 'accepted') {
            $this->line('The provider accepted one test request. Handset delivery is not yet confirmed.');
        }

        return ($result['eligible'] ?? false) && (! $this->option('send') || ($result['state'] ?? null) === 'accepted')
            ? self::SUCCESS : self::FAILURE;
    }
}
