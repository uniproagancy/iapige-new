<?php

namespace App\Services\SmsMarketing;

use App\Models\SmsMarketingConsent as PublicConsent;
use App\Models\SmsMarketingConsentEvent;
use App\Models\SmsMarketingOwnerTestConsent as OwnerConsent;
use App\Models\SmsMarketingTestSend as Attempt;
use App\Models\User;
use App\Services\SmsMarketingConsent;
use App\Support\Phone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Deliberate one-recipient owner testing. Not a campaign or a scheduled job. */
class ManualTest
{
    public const MESSAGE_PREFIX = 'IAPI.GE — სატესტო SMS. უარი: ';

    public const OWNER_TEST_VERSION = '2026-12-14.owner-test.v1';

    public const OWNER_TEST_DISCLOSURE = 'თანახმა ვარ, ჩემს ნომერზე გამოიგზავნოს ერთი IAPI.GE-ის სატესტო SMS. ეს არ არის თანხმობა მარკეტინგულ კამპანიებზე.';

    public function __construct(private readonly SingleRequestSender $sender) {}

    public function available(): bool
    {
        return app(SmsMarketingConsent::class)->available()
            && Schema::hasTable('sms_marketing_owner_test_consents') && Schema::hasTable('sms_marketing_test_sends');
    }

    public function inspect(string $phone, User $actor, bool $ownerOptIn = false): array
    {
        $actor = $this->administrator($actor);
        $phone = $this->phone($phone);
        if (! $this->available()) {
            return ['eligible' => false, 'reason' => 'storage_unavailable'];
        }
        if ($prior = Attempt::where('destination_hash', $this->phoneHash($phone))->first()) {
            return ['eligible' => false, 'reason' => 'already_attempted', 'attempt_id' => $prior->id, 'state' => $prior->state];
        }
        $consent = $this->consent($phone, $actor, $ownerOptIn);
        if ($consent === null) {
            return ['eligible' => false, 'reason' => 'active_explicit_consent_required'];
        }
        $route = $consent['kind'] === 'owner_test' ? 'sms-marketing.test.unsubscribe' : 'sms-marketing.unsubscribe';
        if (! Route::has($route) || ! Route::has($route.'.confirm')) {
            return ['eligible' => false, 'reason' => 'withdrawal_route_unavailable'];
        }
        $url = route($route, ['token' => str_repeat('0', 64)]);
        if (! str_starts_with($url, 'https://') && ! app()->environment('testing')) {
            return ['eligible' => false, 'reason' => 'secure_withdrawal_url_required'];
        }
        if (! $this->sender->ready()) {
            return ['eligible' => false, 'reason' => 'provider_unavailable_or_redirect_configured'];
        }

        return ['eligible' => true, 'reason' => 'ready', 'consent_kind' => $consent['kind'],
            'owner_proof_will_be_created' => $consent['record'] === null];
    }

    public function send(string $phone, User $actor, bool $ownerOptIn = false): array
    {
        $actor = $this->administrator($actor);
        $phone = $this->phone($phone);
        if (! $ownerOptIn) {
            return ['eligible' => false, 'reason' => 'explicit_owner_test_authorization_required'];
        }
        $check = $this->inspect($phone, $actor, $ownerOptIn);
        if (! $check['eligible']) {
            return $check;
        }
        try {
            $attempt = DB::transaction(function () use ($phone, $actor, $ownerOptIn): Attempt {
                $this->administrator($actor);
                $consent = $this->consent($phone, $actor, $ownerOptIn, lock: true);
                if ($consent === null) {
                    $this->invalid('Active explicit consent is required.');
                }
                if ($consent['record'] === null) {
                    // A separate test proof cannot accidentally enter public marketing segmentation.
                    $token = bin2hex(random_bytes(32));
                    $consent['record'] = OwnerConsent::create([
                        'actor_id' => $actor->id, 'phone' => $phone, 'phone_hash' => $this->phoneHash($phone),
                        'is_active' => true, 'source' => 'owner_test', 'source_reference' => 'owner-test:'.Str::uuid(),
                        'text_version' => self::OWNER_TEST_VERSION, 'locale' => 'ka',
                        'disclosure' => self::OWNER_TEST_DISCLOSURE."\n".__('sms_marketing.withdrawal_info', [], 'ka'),
                        'consented_at' => now(), 'withdrawal_token' => $token,
                        'withdrawal_token_hash' => hash('sha256', $token),
                    ]);
                }

                return Attempt::create(['destination_hash' => $this->phoneHash($phone), 'actor_id' => $actor->id,
                    'consent_kind' => $consent['kind'], 'consent_id' => $consent['record']->id,
                    'consent_revision' => $consent['kind'] === 'public' ? $consent['record']->revision : 1,
                    'state' => 'reserved', 'reserved_at' => now()]);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            $prior = Attempt::where('destination_hash', $this->phoneHash($phone))->first();

            return ['eligible' => false, 'reason' => 'already_attempted', 'attempt_id' => $prior?->id];
        }

        try {
            // No row lock is held during the external request. Recheck a withdrawal immediately before it.
            $this->administrator($actor);
            $proof = $this->currentProof($attempt, $phone, $actor);
            if ($proof === null) {
                return $this->finish($attempt, ['state' => 'suppressed', 'http_status' => null, 'provider_code' => null]);
            }
            $route = $attempt->consent_kind === 'owner_test' ? 'sms-marketing.test.unsubscribe' : 'sms-marketing.unsubscribe';
            $text = self::MESSAGE_PREFIX.route($route, ['token' => $proof->withdrawal_token]);
            if (mb_strlen($text) > 300) {
                return $this->finish($attempt, ['state' => 'suppressed', 'http_status' => null, 'provider_code' => null]);
            }
            $reference = 'iapiT'.substr(hash('sha256', (string) $attempt->id), 0, 15);

            return $this->finish($attempt, $this->sender->send($phone, $text, $reference));
        } catch (\Throwable) {
            // A reserved/unknown attempt blocks a duplicate even if reporting fails after HTTP.
            try {
                return $this->finish($attempt, ['state' => 'unknown', 'http_status' => null, 'provider_code' => null]);
            } catch (\Throwable) {
                return ['eligible' => true, 'attempt_id' => $attempt->id, 'state' => 'unknown'];
            }
        }
    }

    public function counts(User $actor): array
    {
        $this->administrator($actor);
        if (! $this->available()) {
            return ['available' => false];
        }

        return ['available' => true, 'public_active' => $this->publicQuery()->count(),
            'owner_test_active' => OwnerConsent::where('is_active', true)->count(), 'test_attempts' => Attempt::count()];
    }

    public function ownerTokenStatus(string $token): ?array
    {
        if (preg_match('/\A[a-f0-9]{64}\z/D', $token) !== 1 || ! $this->available()) {
            return null;
        }
        $record = OwnerConsent::where('withdrawal_token_hash', hash('sha256', $token))->first();

        return $record ? ['alreadyRevoked' => ! $record->is_active, 'locale' => $record->locale] : null;
    }

    public function withdrawOwnerToken(string $token): void
    {
        if (preg_match('/\A[a-f0-9]{64}\z/D', $token) !== 1 || ! $this->available()) {
            return;
        }
        DB::transaction(function () use ($token): void {
            $record = OwnerConsent::where('withdrawal_token_hash', hash('sha256', $token))->lockForUpdate()->first();
            if ($record?->is_active) {
                $record->fill(['is_active' => false, 'withdrawn_at' => now()])->save();
            }
        }, 3);
    }

    private function consent(string $phone, User $actor, bool $ownerOptIn, bool $lock = false): ?array
    {
        if (! $ownerOptIn) {
            $record = $this->publicQuery()->where('phone', $phone)->when($lock, fn ($q) => $q->lockForUpdate())->first();
            if ($record) {
                return ['kind' => 'public', 'record' => $record];
            }
        }
        $record = OwnerConsent::where('phone_hash', $this->phoneHash($phone))->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if ($record) {
            return $record->is_active && (int) $record->actor_id === (int) $actor->id
                && $record->source === 'owner_test' && $record->text_version === self::OWNER_TEST_VERSION
                ? ['kind' => 'owner_test', 'record' => $record] : null;
        }

        return $ownerOptIn ? ['kind' => 'owner_test', 'record' => null] : null;
    }

    private function currentProof(Attempt $attempt, string $phone, User $actor): PublicConsent|OwnerConsent|null
    {
        if ($attempt->consent_kind === 'public') {
            return $this->publicQuery()->whereKey($attempt->consent_id)->where('phone', $phone)
                ->where('revision', $attempt->consent_revision)->first();
        }

        return OwnerConsent::whereKey($attempt->consent_id)->where('phone_hash', $this->phoneHash($phone))
            ->where('actor_id', $actor->id)->where('is_active', true)
            ->where('source', 'owner_test')->where('text_version', self::OWNER_TEST_VERSION)->first();
    }

    private function publicQuery(): Builder
    {
        return PublicConsent::where('is_subscribed', true)->whereNotNull('consented_at')
            ->whereIn('source', ['checkout', 'quick_order', 'sales_chat'])
            ->where('text_version', SmsMarketingConsent::TEXT_VERSION)->whereNotNull('disclosure')
            ->whereExists(fn ($event) => $event->selectRaw('1')->from(SmsMarketingConsentEvent::TABLE)
                ->whereColumn(SmsMarketingConsentEvent::TABLE.'.sms_marketing_consent_id', 'sms_marketing_consents.id')
                ->whereColumn(SmsMarketingConsentEvent::TABLE.'.revision', 'sms_marketing_consents.revision')
                ->where(SmsMarketingConsentEvent::TABLE.'.action', 'opt_in'));
    }

    private function finish(Attempt $attempt, array $result): array
    {
        $attempt->fill($result + ['finished_at' => now()])->save();
        try {
            Log::info('Manual SMS test outcome.', ['attempt_id' => $attempt->id, 'state' => $result['state'],
                'http_status' => $result['http_status'], 'provider_code' => $result['provider_code']]);
        } catch (\Throwable) {
            // The durable reservation still prevents a duplicate.
        }

        return ['eligible' => true, 'attempt_id' => $attempt->id] + $result;
    }

    private function administrator(User $actor): User
    {
        $actor = User::find($actor->id);
        if (! $actor?->isAdmin()) {
            throw new AuthorizationException;
        }

        return $actor;
    }

    private function phone(string $phone): string
    {
        if (preg_match('/\A\h*\+?[0-9][0-9\h().\p{Pd}-]*\z/uD', $phone) !== 1) {
            $this->invalid('One Georgian mobile number is required.');
        }
        $phone = Phone::dial($phone);
        if ($phone === null || preg_match('/\A\+9955[0-9]{8}\z/D', $phone) !== 1) {
            $this->invalid('One Georgian mobile number is required.');
        }

        return $phone;
    }

    private function phoneHash(string $phone): string
    {
        return hash_hmac('sha256', $phone, (string) config('app.key'));
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['smsTest' => $message]);
    }
}
