<?php

namespace App\Services\SmsMarketing;

use App\Models\Product;
use App\Models\SmsMarketingComposeTest as Attempt;
use App\Models\SmsMarketingPreviewTest;
use App\Models\User;
use App\Support\Phone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** One explicit composed test; no campaign, real order, subscription, queue or automatic retry. */
class ComposeTest
{
    public const MAX_BODY = 280;
    public const KEY_MINUTES = 15;

    public function __construct(private readonly SingleRequestSender $sender) {}

    public function available(): bool
    {
        return Schema::hasTable(Attempt::TABLE);
    }

    public function issueKey(User $actor, string $sessionId): string
    {
        $this->admin($actor);
        if ($sessionId === '') {
            $this->invalid('request_token', 'test_key');
        }
        $nonce = now()->timestamp.'.'.bin2hex(random_bytes(32));

        return $nonce.'.'.$this->mac($actor->id.'|'.$sessionId.'|'.$nonce);
    }

    public function send(User $actor, string $sessionId, string $requestKey, string $body, string $input,
        bool $attestation, ?string $productUrl = null, ?int $productId = null): Attempt
    {
        $this->admin($actor);
        if (! $this->available()) {
            $this->invalid('test_phone', 'test_unavailable');
        }
        $issued = $this->verifyKey($actor, $sessionId, $requestKey);
        if (! $attestation) {
            $this->invalid('test_attestation', 'test_attestation');
        }
        $body = trim(str_replace(["\r\n", "\r"], "\n", $body));
        Validator::make(['body' => $body], ['body' => ['required', 'string', 'max:'.self::MAX_BODY,
            'not_regex:/[\x00-\x09\x0b-\x1f\x7f]/u']])->validate();
        $phone = preg_match('/\A[+0-9()\s.\-]+\z/uD', $input) === 1 ? Phone::dial($input) : null;
        if ($phone === null || preg_match('/\A\+9955[0-9]{8}\z/D', $phone) !== 1) {
            $this->invalid('test_phone', 'test_phone');
        }
        $productUrl = ($productUrl = trim((string) $productUrl)) === '' ? null : $productUrl;
        $payloadHash = $this->mac(json_encode([$phone, $body, $productUrl, $productId], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $sessionHash = $this->mac($sessionId);
        $requestHash = hash('sha256', $requestKey);
        $reserved = false;
        $attempt = DB::transaction(function () use ($actor, $issued, $requestHash, $sessionHash, $payloadHash,
            $body, $phone, $productUrl, $productId, &$reserved): Attempt {
            // Same lock as preview tests: one shared hourly budget for other numbers.
            $freshActor = User::whereKey($actor->id)->lockForUpdate()->first();
            $this->admin($freshActor);
            $existing = Attempt::where('request_hash', $requestHash)->lockForUpdate()->first();
            if ($existing) {
                if ((int) $existing->actor_id !== (int) $actor->id || ! hash_equals($existing->session_hash, $sessionHash)
                    || ! hash_equals($existing->payload_hash, $payloadHash)) {
                    $this->invalid('request_token', 'test_key');
                }

                return $existing;
            }
            if ($issued < now()->subMinutes(self::KEY_MINUTES)->timestamp || $issued > now()->addSeconds(30)->timestamp) {
                $this->invalid('request_token', 'test_key');
            }
            if (! $this->sender->ready()) {
                $this->invalid('test_phone', 'test_unavailable');
            }
            if (! app(OwnerReconsent::class)->isOwnPhone($freshActor, $phone)
                && self::recentAttempts((int) $freshActor->id) >= PreviewTest::HOURLY_LIMIT) {
                $this->invalid('test_phone', 'test_limit');
            }
            $context = $this->context($productUrl, $productId);
            $rendered = $this->render($this->withInterestLink($body), $context);
            $token = bin2hex(random_bytes(32));
            $message = "IAPI.GE — სატესტო SMS\n".$rendered."\n\nსატესტო SMS-ზე უარის თქმა: ".$this->canonical('sms-marketing.compose.unsubscribe', ['token' => $token]);
            if (mb_strlen($message) > 600) {
                $this->invalid('body', 'body');
            }
            $result = Attempt::create(['actor_id' => $actor->id, 'request_hash' => $requestHash, 'session_hash' => $sessionHash,
                'payload_hash' => $payloadHash, 'phone' => $phone, 'destination_hash' => $this->mac($phone),
                'message' => $message, 'product_context' => $context, 'attestation' => PreviewTest::ATTESTATION,
                'attested_at' => now(), 'state' => 'reserved', 'reserved_at' => now(), 'withdrawal_token' => $token,
                'withdrawal_token_hash' => hash('sha256', $token)]);
            $reserved = true;

            return $result;
        }, 3);
        if (! $reserved) {
            return $attempt;
        }

        try {
            $permitted = DB::transaction(function () use ($attempt, $actor, $productUrl, $productId): bool {
                $this->admin($actor);
                $current = Attempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
                if ($current->state !== 'reserved' || $current->provider_attempted_at !== null || $current->withdrawn_at !== null) {
                    return false;
                }
                $context = $this->context($productUrl, $productId);
                if (($current->product_context['signature'] ?? null) !== $context['signature']) {
                    return false;
                }
                $current->update(['provider_attempted_at' => now()]);

                return true;
            }, 3);
            $result = $permitted ? $this->sender->send($phone, $attempt->message, 'iapiD'.substr(hash('sha256', (string) $attempt->id), 0, 15))
                : ['state' => 'skipped'];
            if (($result['state'] ?? null) === 'suppressed') {
                $result['state'] = 'skipped';
            }
            Attempt::whereKey($attempt->id)->where('state', 'reserved')->update($result + ['finished_at' => now()]);
        } catch (\Throwable) {
            // Never send again for a reserved key, including a timeout or a failed outcome write.
            try {
                Attempt::whereKey($attempt->id)->where('state', 'reserved')->update(['state' => 'unknown', 'finished_at' => now()]);
            } catch (\Throwable) {
                // Durable reservation remains the non-retryable audit record.
            }
        }

        return $attempt->fresh();
    }

    public static function recentAttempts(int $actorId): int
    {
        $actor = User::find($actorId);
        $ownPhone = $actor ? Phone::dial((string) $actor->phone) : null;
        $ownHash = $ownPhone !== null && app(OwnerReconsent::class)->isOwnPhone($actor, $ownPhone)
            ? hash_hmac('sha256', $ownPhone, (string) config('app.key')) : null;
        $count = 0;
        foreach ([Attempt::TABLE, SmsMarketingPreviewTest::TABLE] as $table) {
            if (Schema::hasTable($table)) {
                $query = DB::table($table)->where('actor_id', $actorId)->where('attested_at', '>', now()->subHour());
                if ($ownHash !== null) {
                    // Exclude only this actor's exact configured destination, never other numbers.
                    $query->where(fn ($destination) => $destination->whereNull('destination_hash')->orWhere('destination_hash', '!=', $ownHash));
                }
                $count += $query->count();
            }
        }

        return $count;
    }

    public function history(User $actor): \Illuminate\Support\Collection
    {
        $this->admin($actor);

        return $this->available() ? Attempt::where('actor_id', $actor->id)->latest('id')->limit(20)->get()->map(fn (Attempt $test) => [
            'id' => $test->id, 'masked_phone' => '+9955*****'.substr($test->phone, -3), 'state' => $test->state,
            'created_at' => $test->created_at, 'provider_attempted_at' => $test->provider_attempted_at,
            'finished_at' => $test->finished_at, 'product_context' => $test->product_context,
        ]) : collect();
    }

    public function tokenStatus(string $token): ?array
    {
        $row = $this->token($token);

        return $row ? ['alreadyRevoked' => $row->withdrawn_at !== null] : null;
    }

    public function withdraw(string $token): void
    {
        if ($row = $this->token($token)) {
            Attempt::whereKey($row->id)->whereNull('withdrawn_at')->update(['withdrawn_at' => now()]);
        }
    }

    private function token(string $token): ?Attempt
    {
        return $this->available() && preg_match('/\A[a-f0-9]{64}\z/D', $token) === 1
            ? Attempt::where('withdrawal_token_hash', hash('sha256', $token))->first() : null;
    }

    private function context(?string $url, ?int $id): array
    {
        $product = null;
        if ($url !== null) {
            $parts = parse_url($url);
            if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https'
                || ! in_array(strtolower($parts['host'] ?? ''), ['iapi.ge', 'www.iapi.ge'], true)
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
                || (isset($parts['port']) && $parts['port'] !== 443)
                || ! preg_match('~\A/(?:ka/|en/)?product/([^/]+)\z~uD', $parts['path'] ?? '', $match)) {
                $this->invalid('product_url', 'test_product');
            }
            $slug = rawurldecode($match[1]);
            if (! $this->safeSlug($slug)) {
                $this->invalid('product_url', 'test_product');
            }
            $matches = Product::active()->whereHas('translations', fn ($q) => $q->where('slug', $slug))->limit(2)->get();
            if ($matches->count() !== 1) {
                $this->invalid('product_url', 'test_product');
            }
            $product = $matches->first();
            if ($id !== null && (int) $product->id !== $id) {
                $this->invalid('product_url', 'test_product');
            }
        } elseif ($id !== null) {
            $product = Product::active()->find($id);
            if (! $product) {
                $this->invalid('product_id', 'test_product');
            }
        }
        $context = ['product_id' => null, 'product_name' => null, 'product_link' => null,
            'interest_link' => $this->canonical('home'), 'interest_link_kind' => 'home'];
        if ($product) {
            $locale = in_array(app()->getLocale(), ['ka', 'en'], true) ? app()->getLocale() : 'ka';
            $name = trim((string) $product->translatedValue('name', $locale));
            $slug = trim((string) $product->translatedValue('slug', $locale));
            if (! $product->isLive() || $name === '' || ! $this->safeSlug($slug) || preg_match('/[\x00-\x1f\x7f]/u', $name)
                || Product::active()->whereHas('translations', fn ($q) => $q->where('slug', $slug))->count() !== 1) {
                $this->invalid('product_url', 'test_product');
            }
            $link = $this->canonical('product', ['slug' => $slug]);
            $context = ['product_id' => (int) $product->id, 'product_name' => $name, 'product_link' => $link,
                'interest_link' => $link, 'interest_link_kind' => 'product'];
        }
        $context['signature'] = hash('sha256', json_encode($context, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return $context;
    }

    private function render(string $body, array $context): string
    {
        if ((str_contains($body, '{product_link}') || str_contains($body, '{product_name}')) && $context['product_id'] === null) {
            $this->invalid('product_url', 'test_product_required');
        }

        return strtr($body, ['{product_link}' => $context['product_link'] ?? '', '{product_name}' => $context['product_name'] ?? '',
            '{interest_link}' => $context['interest_link']]);
    }

    private function withInterestLink(string $body): string
    {
        return str_contains($body, '{product_link}') || str_contains($body, '{interest_link}') || preg_match('~https?://\S+~iu', $body)
            ? $body : $body."\n{interest_link}";
    }

    private function canonical(string $route, array $parameters = []): string
    {
        $origin = rtrim((string) config('app.url'), '/');
        $parts = parse_url($origin);
        $testing = app()->environment('testing');
        if (! is_array($parts) || ! isset($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query'])
            || isset($parts['fragment']) || ! in_array($parts['scheme'] ?? null, $testing ? ['http', 'https'] : ['https'], true)
            || (! $testing && (! in_array(strtolower($parts['host']), ['iapi.ge', 'www.iapi.ge'], true)
                || (isset($parts['port']) && $parts['port'] !== 443))) || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
            $this->invalid('test_phone', 'test_unavailable');
        }
        $path = route($route, $parameters, false);
        if (! str_starts_with($path, '/') || str_starts_with($path, '//') || preg_match('/[\x00-\x20\x7f]/', $path)) {
            $this->invalid('test_phone', 'test_unavailable');
        }

        return $origin.$path;
    }

    private function safeSlug(string $slug): bool
    {
        return $slug !== '' && ! preg_match('~[/\\\\?#%\x00-\x20\x7f]~u', $slug);
    }

    private function verifyKey(User $actor, string $sessionId, string $key): int
    {
        if ($sessionId === '' || ! preg_match('/\A([0-9]{10})\.([a-f0-9]{64})\.([a-f0-9]{64})\z/D', $key, $parts)
            || ! hash_equals($this->mac($actor->id.'|'.$sessionId.'|'.$parts[1].'.'.$parts[2]), $parts[3])) {
            $this->invalid('request_token', 'test_key');
        }

        return (int) $parts[1];
    }

    private function mac(string $value): string
    {
        return hash_hmac('sha256', $value, (string) config('app.key'));
    }

    private function admin(?User $actor): void
    {
        if (! $actor || ! User::find($actor->id)?->isAdmin()) {
            throw new AuthorizationException;
        }
    }

    private function invalid(string $field, string $key): never
    {
        throw ValidationException::withMessages([$field => __('sms_campaigns.errors.'.$key)]);
    }
}
