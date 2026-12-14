<?php

namespace App\Services\SmsMarketing;

use App\Models\SmsMarketingCampaign as Campaign;
use App\Models\SmsMarketingPreviewTest as Attempt;
use App\Models\User;
use App\Support\Phone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Explicit one-number preview test. This never subscribes a phone to marketing. */
class PreviewTest
{
    public const ATTESTATION = 'ტესტის ნომერი ჩემია ან მიმღები თანახმაა ამ ერთ სატესტო SMS-ზე';
    public const HOURLY_LIMIT = 5;

    public function __construct(private readonly SingleRequestSender $sender) {}

    public function send(int $campaignId, User $actor, string $input, bool $attestation, ?int $sampleId = null): Attempt
    {
        $this->admin($actor);
        if (! Schema::hasTable(Attempt::TABLE) || ! $this->sender->ready()) {
            $this->invalid('test_phone', 'test_unavailable');
        }
        if (! $attestation) {
            $this->invalid('test_attestation', 'test_attestation');
        }
        $phone = preg_match('/\A[+0-9()\s.\-]+\z/uD', $input) === 1 ? Phone::dial($input) : null;
        if ($phone === null || preg_match('/\A\+9955[0-9]{8}\z/D', $phone) !== 1) {
            $this->invalid('test_phone', 'test_phone');
        }
        $attempt = DB::transaction(function () use ($campaignId, $actor, $phone, $sampleId): Attempt {
            // The admin row serializes the shared hourly budget for other numbers.
            $freshActor = User::whereKey($actor->id)->lockForUpdate()->first();
            $this->admin($freshActor);
            $campaign = Campaign::whereKey($campaignId)->lockForUpdate()->firstOrFail();
            $this->preview($campaign, $freshActor);
            $hash = hash_hmac('sha256', $phone, (string) config('app.key'));
            if (Attempt::where('campaign_id', $campaignId)->where('destination_hash', $hash)->exists()) {
                $this->invalid('test_phone', 'test_duplicate');
            }
            if (! app(OwnerReconsent::class)->isOwnPhone($freshActor, $phone)
                && ComposeTest::recentAttempts((int) $freshActor->id) >= self::HOURLY_LIMIT) {
                $this->invalid('test_phone', 'test_limit');
            }
            $sample = $campaign->deliveries()->when($sampleId !== null, fn ($q) => $q->whereKey($sampleId))->orderBy('id')->first();
            if (! $sample || $sample->state !== 'preview') {
                $this->invalid('sample_delivery_id', 'test_unavailable');
            }
            // Remove exactly the managed customer footer, including its bearer withdrawal URL.
            $separator = strrpos($sample->message, "\n\nIAPI.GE\n");
            if ($separator === false) {
                $this->invalid('sample_delivery_id', 'test_unavailable');
            }
            $token = bin2hex(random_bytes(32));
            $body = substr($sample->message, 0, $separator);
            $message = "IAPI.GE — სატესტო SMS\n".$body."\n\nსატესტო SMS-ზე უარის თქმა: ".$this->withdrawalUrl($token);
            if (mb_strlen($message) > 600) {
                $this->invalid('test_phone', 'test_unavailable');
            }

            return Attempt::create(['campaign_id' => $campaignId, 'actor_id' => $actor->id, 'sample_delivery_id' => $sample->id,
                'phone' => $phone, 'destination_hash' => $hash, 'attestation' => self::ATTESTATION, 'attested_at' => now(),
                'message' => $message, 'state' => 'reserved', 'reserved_at' => now(), 'withdrawal_token' => $token,
                'withdrawal_token_hash' => hash('sha256', $token)]);
        }, 3);

        try {
            $permitted = DB::transaction(function () use ($attempt, $actor): bool {
                $this->admin($actor);
                $campaign = Campaign::whereKey($attempt->campaign_id)->lockForUpdate()->firstOrFail();
                $this->preview($campaign, $actor);
                $current = Attempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
                if ($current->state !== 'reserved' || $current->withdrawn_at !== null || $current->provider_attempted_at !== null) {
                    return false;
                }
                $current->update(['provider_attempted_at' => now()]);

                return true;
            }, 3);
            $result = $permitted ? $this->sender->send($phone, $attempt->message, 'iapiP'.substr(hash('sha256', (string) $attempt->id), 0, 15))
                : ['state' => 'skipped'];
            if (($result['state'] ?? null) === 'suppressed') {
                $result['state'] = 'skipped';
            }
            Attempt::whereKey($attempt->id)->where('state', 'reserved')->update($result + ['finished_at' => now()]);
        } catch (\Throwable) {
            // Reservation is durable: an uncertain request can never be retried for this preview and phone.
            try {
                Attempt::whereKey($attempt->id)->where('state', 'reserved')->update(['state' => 'unknown', 'finished_at' => now()]);
            } catch (\Throwable) {
                // Retain the blocking reservation if outcome persistence also fails.
            }
        }

        return $attempt->fresh();
    }

    public function details(Campaign $campaign, User $actor): array
    {
        $this->admin($actor);
        $installed = Schema::hasTable(Attempt::TABLE);
        $rows = $installed ? Attempt::where('campaign_id', $campaign->id)->orderBy('id')->get()->map(fn (Attempt $test) => [
            'id' => $test->id, 'masked_phone' => '+9955*****'.substr($test->phone, -3), 'state' => $test->state,
            'provider_attempted_at' => $test->provider_attempted_at, 'finished_at' => $test->finished_at,
        ]) : collect();

        return ['previewTests' => $rows, 'canTest' => $installed && (int) $campaign->actor_id === (int) $actor->id
            && $campaign->state === 'preview' && $campaign->preview_expires_at->gt(now()), 'testHourlyLimit' => self::HOURLY_LIMIT];
    }

    public function tokenStatus(string $token): ?array
    {
        $row = $this->token($token);

        return $row ? ['alreadyRevoked' => $row->withdrawn_at !== null] : null;
    }

    public function withdraw(string $token): void
    {
        $row = $this->token($token);
        if ($row) {
            Attempt::whereKey($row->id)->whereNull('withdrawn_at')->update(['withdrawn_at' => now()]);
        }
    }

    private function token(string $token): ?Attempt
    {
        return Schema::hasTable(Attempt::TABLE) && preg_match('/\A[a-f0-9]{64}\z/D', $token) === 1
            ? Attempt::where('withdrawal_token_hash', hash('sha256', $token))->first() : null;
    }

    private function withdrawalUrl(string $token): string
    {
        $origin = rtrim((string) config('app.url'), '/');
        $url = parse_url($origin);
        $testing = app()->environment('testing');
        if (! is_array($url) || ! isset($url['host']) || isset($url['user']) || isset($url['pass']) || isset($url['query'])
            || isset($url['fragment']) || ! in_array($url['scheme'] ?? null, $testing ? ['https', 'http'] : ['https'], true)
            || (! $testing && (! in_array(strtolower($url['host']), ['iapi.ge', 'www.iapi.ge'], true)
                || (isset($url['port']) && $url['port'] !== 443)))) {
            $this->invalid('test_phone', 'test_unavailable');
        }

        return $origin.route('sms-marketing.preview.unsubscribe', ['token' => $token], false);
    }

    private function preview(Campaign $campaign, User $actor): void
    {
        if ((int) $campaign->actor_id !== (int) $actor->id) {
            throw new AuthorizationException;
        }
        if ($campaign->state !== 'preview' || $campaign->preview_expires_at->lte(now())) {
            $this->invalid('test_phone', 'test_unavailable');
        }
    }

    private function admin(?User $actor): void
    {
        if (! $actor || ! User::find($actor->id)?->isAdmin()) {
            throw new AuthorizationException;
        }
    }

    private function invalid(string $field, string $error): never
    {
        throw ValidationException::withMessages([$field => __('sms_campaigns.errors.'.$error)]);
    }
}
