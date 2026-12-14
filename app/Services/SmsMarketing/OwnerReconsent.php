<?php

namespace App\Services\SmsMarketing;

use App\Models\SmsMarketingConsent as Consent;
use App\Models\SmsMarketingConsentEvent;
use App\Models\User;
use App\Services\SmsMarketingConsent;
use App\Support\Phone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Explicit renewal of the configured administrator's own revoked consent; never sends SMS. */
class OwnerReconsent
{
    public const SOURCE = 'owner_self_renewal';

    private readonly string $settingsPath;

    public function __construct(?string $testConfigPath = null)
    {
        if ($testConfigPath !== null && ! app()->environment('testing')) {
            throw new InvalidArgumentException('The SMS owner settings path cannot be overridden.');
        }
        $this->settingsPath = $testConfigPath ?? storage_path('app/private/iapi-sms-owner-renewal.json');
    }

    /** Internal authority only; never pass the private phone/configuration to a public response. */
    public function settings(): ?array
    {
        if (! is_file($this->settingsPath) || ! is_readable($this->settingsPath) || filesize($this->settingsPath) > 2048) {
            return null;
        }
        try {
            $json = json_decode((string) file_get_contents($this->settingsPath), true, 8, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }
        if (! is_array($json) || ! isset($json['actor_id'], $json['phone'])
            || ! (is_int($json['actor_id']) || (is_string($json['actor_id']) && ctype_digit($json['actor_id'])))
            || (int) $json['actor_id'] < 1 || ! is_string($json['phone'])
            || preg_match('/\A[+0-9()\s.\-]+\z/uD', $json['phone']) !== 1) {
            return null;
        }
        $phone = Phone::dial($json['phone']);
        $owner = User::find((int) $json['actor_id']);
        if ($phone === null || preg_match('/\A\+9955[0-9]{8}\z/D', $phone) !== 1
            || ! $owner?->isAdmin() || Phone::dial((string) $owner->phone) !== $phone) {
            return null;
        }

        return ['actor_id' => (int) $owner->id, 'phone' => $phone];
    }

    public function renewableConsentId(User $actor): ?int
    {
        $settings = $this->settings();
        if (! $this->available() || ! User::find($actor->id)?->isAdmin() || $settings === null
            || (int) $actor->id !== $settings['actor_id']) {
            return null;
        }

        $id = Consent::where('phone', $settings['phone'])->where('is_subscribed', false)
            ->whereNotNull('withdrawn_at')->where('revision', '>', 0)->value('id');

        return $id === null ? null : (int) $id;
    }

    /** Narrow self-test exception; this does not grant or replace marketing consent. */
    public function isOwnPhone(User $actor, string $phone): bool
    {
        $settings = $this->settings();
        if ($settings === null || (int) $actor->id !== $settings['actor_id']
            || preg_match('/\A[+0-9()\s.\-]+\z/uD', $phone) !== 1) {
            return false;
        }
        $normalized = Phone::dial($phone);

        return $normalized !== null && hash_equals($settings['phone'], $normalized);
    }

    public function renew(int $id, User $actor, int $expectedRevision, bool $confirmed): Consent
    {
        $fresh = User::find($actor->id);
        if (! $fresh?->isAdmin()) {
            throw new AuthorizationException;
        }
        if (! $confirmed) {
            $this->invalid('confirm_own_consent', 'required');
        }
        if (! $this->available()) {
            $this->invalid('confirm_own_consent', 'unavailable');
        }

        return DB::transaction(function () use ($id, $actor, $expectedRevision): Consent {
            $fresh = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $settings = $this->settings();
            if (! $fresh->isAdmin() || $settings === null || (int) $fresh->id !== $settings['actor_id']) {
                throw new AuthorizationException;
            }
            $record = Consent::whereKey($id)->lockForUpdate()->firstOrFail();
            if (! hash_equals($settings['phone'], $record->phone)) {
                throw new AuthorizationException;
            }
            if ($record->is_subscribed || $record->withdrawn_at === null || $expectedRevision < 1
                || (int) $record->revision !== $expectedRevision) {
                $this->invalid('revision', 'changed');
            }
            $locale = in_array(app()->getLocale(), ['ka', 'en'], true) ? app()->getLocale() : 'ka';
            $statementKey = 'sms_marketing_admin.owner_renewal.own_statement';
            $statement = __($statementKey, [], $locale);
            if ($statement === $statementKey) {
                $this->invalid('confirm_own_consent', 'unavailable');
            }
            $disclosure = $statement."\n".__('sms_marketing.opt_in', [], $locale)."\n".__('sms_marketing.withdrawal_info', [], $locale);
            $revision = (int) $record->revision + 1;
            $reference = 'owner:'.$fresh->id.':consent:'.$record->id.':revision:'.$revision;
            $record->fill(['is_subscribed' => true, 'consented_at' => now(), 'withdrawn_at' => null,
                'text_version' => SmsMarketingConsent::TEXT_VERSION, 'disclosure' => $disclosure, 'locale' => $locale,
                'source' => self::SOURCE, 'source_reference' => $reference, 'user_id' => $fresh->id, 'revision' => $revision])->save();
            $record->events()->create(['action' => 'opt_in', 'revision' => $revision,
                'source' => self::SOURCE, 'source_reference' => $reference, 'user_id' => $fresh->id,
                'text_version' => SmsMarketingConsent::TEXT_VERSION, 'disclosure' => $disclosure, 'locale' => $locale,
                'idempotency_key' => hash('sha256', json_encode([self::SOURCE, $reference, SmsMarketingConsent::TEXT_VERSION], JSON_THROW_ON_ERROR))]);

            return $record;
        }, 3);
    }

    private function available(): bool
    {
        return Schema::hasTable(Consent::TABLE) && Schema::hasTable(SmsMarketingConsentEvent::TABLE);
    }

    private function invalid(string $field, string $key): never
    {
        throw ValidationException::withMessages([$field => __('sms_marketing_admin.owner_renewal.errors.'.$key)]);
    }
}
