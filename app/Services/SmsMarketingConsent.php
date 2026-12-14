<?php

namespace App\Services;

use App\Models\SmsMarketingConsent as Consent;
use App\Models\SmsMarketingConsentEvent as ConsentEvent;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use App\Support\Phone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/** Customer SMS preferences only. This service never sends a message. */
class SmsMarketingConsent
{
    public const TEXT_VERSION = '2026-12-14.v1';

    public function available(): bool
    {
        return Schema::hasTable(Consent::TABLE) && Schema::hasTable(ConsentEvent::TABLE);
    }

    /** Optional preferences must not prevent a customer's order or contact request. */
    public function recordSafely(string $phone, bool $accepted, string $source, string $sourceReference, ?int $userId = null, ?string $locale = null): ?Consent
    {
        try {
            return $this->record($phone, $accepted, $source, $sourceReference, $userId, $locale);
        } catch (\Throwable $e) {
            // Do not log SQL exception messages, phone numbers, tokens or disclosure contents.
            try {
                Log::warning('Optional SMS marketing consent could not be stored.', ['source' => $source, 'exception' => get_class($e)]);
            } catch (\Throwable) {
                // A logging failure must not interfere with the customer's core request.
            }

            return null;
        }
    }

    public function record(string $phone, bool $accepted, string $source, string $sourceReference, ?int $userId = null, ?string $locale = null): ?Consent
    {
        if (! $accepted || ! $this->available()) {
            return null;
        }
        if (preg_match('/\A\h*\+?[0-9][0-9\h().\p{Pd}-]*\z/uD', $phone) !== 1) {
            return null;
        }
        $phone = Phone::dial($phone);
        if ($phone === null || preg_match('/\A\+9955[0-9]{8}\z/D', $phone) !== 1) {
            return null;
        }
        if (! in_array($source, ['checkout', 'quick_order', 'sales_chat'], true)
            || preg_match('/\A[A-Za-z0-9:_-]{1,100}\z/D', $sourceReference) !== 1) {
            throw new InvalidArgumentException('Invalid SMS consent source.');
        }
        $locale = in_array($locale, ['ka', 'en'], true) ? $locale : (in_array(app()->getLocale(), ['ka', 'en'], true) ? app()->getLocale() : 'ka');
        $key = hash('sha256', json_encode([$source, $sourceReference, self::TEXT_VERSION], JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use ($phone, $source, $sourceReference, $userId, $locale, $key): ?Consent {
                $prior = ConsentEvent::where('idempotency_key', $key)->first();
                if ($prior) {
                    $existing = Consent::whereKey($prior->sms_marketing_consent_id)->lockForUpdate()->firstOrFail();

                    return hash_equals($existing->phone, $phone) ? $existing : null;
                }
                $token = bin2hex(random_bytes(32));
                $record = Consent::firstOrCreate(['phone' => $phone], [
                    'withdrawal_token' => $token, 'withdrawal_token_hash' => hash('sha256', $token),
                ]);
                $record = Consent::whereKey($record->id)->lockForUpdate()->firstOrFail();
                $disclosure = __('sms_marketing.opt_in', [], $locale)."\n".__('sms_marketing.withdrawal_info', [], $locale);
                $record->fill(['is_subscribed' => true, 'consented_at' => now(), 'withdrawn_at' => null,
                    'text_version' => self::TEXT_VERSION, 'disclosure' => $disclosure, 'locale' => $locale,
                    'source' => $source, 'source_reference' => $sourceReference, 'user_id' => $userId,
                    'revision' => $record->revision + 1])->save();
                $record->events()->create(['action' => 'opt_in', 'revision' => $record->revision,
                    'source' => $source, 'source_reference' => $sourceReference, 'user_id' => $userId,
                    'text_version' => self::TEXT_VERSION, 'disclosure' => $disclosure, 'locale' => $locale,
                    'idempotency_key' => $key]);

                return $record;
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            $prior = ConsentEvent::where('idempotency_key', $key)->first();
            if (! $prior) {
                throw $e;
            }
            $existing = Consent::findOrFail($prior->sms_marketing_consent_id);

            return hash_equals($existing->phone, $phone) ? $existing : null;
        }
    }

    /** The token is an opaque withdrawal capability, never a phone-number lookup. */
    public function tokenStatus(string $token): ?array
    {
        if (! $this->validToken($token) || ! $this->available()) {
            return null;
        }
        $record = Consent::where('withdrawal_token_hash', hash('sha256', $token))->first();

        return $record ? ['alreadyRevoked' => ! $record->is_subscribed, 'locale' => in_array($record->locale, ['ka', 'en'], true) ? $record->locale : 'ka'] : null;
    }

    public function withdraw(string $token): bool
    {
        if (! $this->validToken($token) || ! $this->available()) {
            return false;
        }

        return DB::transaction(function () use ($token): bool {
            $record = Consent::where('withdrawal_token_hash', hash('sha256', $token))->lockForUpdate()->first();
            if (! $record) {
                return false;
            }
            $this->revoke($record, 'withdrawal_link');

            return true;
        }, 3);
    }

    /** Staff may action an explicit withdrawal received through the published contact email. */
    public function withdrawForSupport(string $phone, User $actor): bool
    {
        $actor = User::find($actor->id);
        if (! $actor?->isAdmin()) {
            throw new AuthorizationException;
        }
        $phone = Phone::dial($phone);
        if ($phone === null || ! $this->available()) {
            return false;
        }

        return DB::transaction(function () use ($phone, $actor): bool {
            $record = Consent::where('phone', $phone)->lockForUpdate()->first();
            if (! $record) {
                return false;
            }
            $this->revoke($record, 'support_request', (int) $actor->id);

            return true;
        }, 3);
    }

    private function revoke(Consent $record, string $source, ?int $actorId = null): void
    {
        if (! $record->is_subscribed) {
            return;
        }
        $record->fill(['is_subscribed' => false, 'withdrawn_at' => now(), 'revision' => $record->revision + 1])->save();
        $record->events()->create(['action' => 'withdraw', 'revision' => $record->revision,
            'source' => $source, 'user_id' => $actorId, 'text_version' => $record->text_version,
            'disclosure' => $record->disclosure, 'locale' => $record->locale]);
    }

    /** Internal use only: build a future preference link without exposing consent records. */
    public function withdrawalUrl(Consent $record): string
    {
        return route('sms-marketing.unsubscribe', ['token' => $record->withdrawal_token]);
    }

    private function validToken(string $token): bool
    {
        return preg_match('/\A[a-f0-9]{64}\z/D', $token) === 1;
    }
}
