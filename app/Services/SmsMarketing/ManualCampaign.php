<?php

namespace App\Services\SmsMarketing;

use App\Models\Order;
use App\Models\Category;
use App\Models\Product;
use App\Models\Language;
use App\Models\SmsMarketingCampaign as Campaign;
use App\Models\SmsMarketingConsent as Consent;
use App\Models\SmsMarketingConsentEvent;
use App\Models\SmsMarketingDelivery as Delivery;
use App\Models\User;
use App\Services\SmsMarketingConsent;
use App\Support\Phone;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Only an administrator-confirmed immutable campaign can be processed, one recipient per request. */
class ManualCampaign
{
    public const MANUAL_SELECTION_LIMIT = 5000;
    public const MAX_RECIPIENTS = self::MANUAL_SELECTION_LIMIT;
    public const MAX_BODY = 280;
    public const PREVIEW_MINUTES = 15;
    public const COOLDOWN_HOURS = 24;
    public const SEND_WINDOW_MINUTES = 30;
    public const MAX_SEND_WINDOW_MINUTES = 1440;
    public const PROCESS_DELAY_MS = 250;
    public const DELIVERY_STATES = ['preview', 'queued', 'reserved', 'accepted', 'rejected', 'unknown', 'skipped'];

    public function __construct(private readonly SingleRequestSender $sender) {}

    public function available(): bool
    {
        return app(SmsMarketingConsent::class)->available() && Schema::hasTable('sms_marketing_campaigns')
            && Schema::hasTable('sms_marketing_deliveries');
    }

    public function audience(User $actor, array $statuses = [], int $page = 1, array $filters = []): LengthAwarePaginator
    {
        return $this->audienceData($actor, $statuses, $page, $filters)['candidates'];
    }

    public function audienceData(User $actor, array $statuses = [], int $page = 1, array $filters = []): array
    {
        $this->administrator($actor);
        $this->installed();
        $this->validateStatuses($statuses);
        $filters = $this->dateFilters($filters);
        $rows = $this->rows($this->publicConsents()->orderByDesc('id')->get(['id', 'phone', 'revision', 'source_reference', 'locale', 'consented_at']), actor: $actor)
            ->filter(fn (array $row) => ($statuses === [] || in_array($row['order_status'], $statuses, true)) && $this->matchesDates($row, $filters))->values();

        return ['candidates' => new LengthAwarePaginator($rows->forPage(max(1, $page), 50)->values(), $rows->count(), 50, max(1, $page),
            ['path' => LengthAwarePaginator::resolveCurrentPath(), 'query' => request()->query()]),
            'filteredEligibleCount' => $rows->where('eligible', true)->count(),
            'personalizationUnavailableCount' => $rows->where('eligible', true)->where('personalization_ready', false)->count()];
    }

    public function preview(User $actor, string $body, array $consentIds, array $statuses = [], bool $selectAll = false, array $filters = []): array
    {
        $actor = $this->administrator($actor);
        $this->installed();
        $body = trim(str_replace(["\r\n", "\r"], "\n", $body));
        $rules = ['body' => ['required', 'string', 'max:'.self::MAX_BODY, 'not_regex:/[\x00-\x09\x0b-\x1f\x7f]/u']];
        if (! $selectAll) {
            $rules += ['consent_ids' => ['required', 'array', 'min:1', 'max:'.self::MANUAL_SELECTION_LIMIT],
                'consent_ids.*' => ['required', 'integer', 'min:1', 'distinct']];
        }
        Validator::make(['body' => $body, 'consent_ids' => $consentIds], $rules,
            ['body.required' => __('sms_campaigns.errors.body'), 'consent_ids.required' => __('sms_campaigns.errors.selection')])->validate();
        $body = $this->withInterestLink($body);
        $this->validateStatuses($statuses);
        $filters = $this->dateFilters($filters);
        if (! $this->sender->ready()) {
            $this->invalid('campaign', 'unavailable');
        }

        return DB::transaction(function () use ($actor, $body, $consentIds, $statuses, $selectAll, $filters): array {
            $consents = $this->publicConsents()->when(! $selectAll, fn ($query) => $query->whereKey($consentIds))
                ->orderBy('id')->lockForUpdate()->get();
            $rows = $this->rows($consents, actor: $actor)->keyBy('consent_id');
            if ($selectAll) {
                // Selection is resolved server-side over every page, never from posted IDs.
                $rows = $rows->filter(fn (array $row) => $row['eligible']
                    && ($statuses === [] || in_array($row['order_status'], $statuses, true)) && $this->matchesDates($row, $filters));
                if ($rows->isEmpty()) {
                    $this->invalid('consent_ids', 'selection');
                }
                $consents = $consents->whereIn('id', $rows->keys()->all());
            } else {
                if ($rows->count() !== count($consentIds)) {
                    $this->invalid('consent_ids', 'changed');
                }
                foreach ($rows as $row) {
                    if (($statuses !== [] && ! in_array($row['order_status'], $statuses, true)) || ! $this->matchesDates($row, $filters)) {
                        $this->invalid('consent_ids', 'changed');
                    }
                    if (! $row['eligible']) {
                        $this->invalid('consent_ids', 'cooldown');
                    }
                }
            }
            $personalized = $this->hasProductTokens($body) || str_contains($body, '{interest_link}');
            if ($this->hasProductTokens($body) && ($unavailable = $rows->where('personalization_ready', false))->isNotEmpty()) {
                throw ValidationException::withMessages(['consent_ids' => __('sms_campaigns.errors.personalization', [
                    'count' => $unavailable->count(), 'orders' => $unavailable->take(10)->pluck('order_number')->implode(', '),
                ])]);
            }
            $token = bin2hex(random_bytes(32));
            $campaign = Campaign::create(['actor_id' => $actor->id, 'state' => 'preview', 'body' => $body,
                'statuses' => array_values($statuses), 'audience_filters' => $filters, 'confirmation_token_hash' => hash('sha256', $token),
                'preview_expires_at' => now()->addMinutes(self::PREVIEW_MINUTES)]);
            $inserts = [];
            $stamp = now();
            foreach ($consents as $consent) {
                $row = $rows[$consent->id];
                $rendered = $personalized ? strtr($body, ['{product_link}' => $row['product_link'] ?? '',
                    '{product_name}' => $row['product_name'] ?? '', '{interest_link}' => $row['interest_link']]) : $body;
                $delivery = new Delivery([
                    'campaign_id' => $campaign->id, 'consent_id' => $consent->id, 'consent_revision' => $consent->revision,
                    'phone' => $consent->phone, 'destination_hash' => $this->phoneHash($consent->phone),
                    'order_id' => $row['order_id'], 'order_number' => $row['order_number'],
                    'order_status' => $row['order_status'], 'order_saved_status' => $row['order_saved_status'],
                    'interest' => $row['interest'], 'interest_signature' => $this->recipientSignature($row, $body),
                    'personalization_context' => $personalized ? collect($row)->only(['product_id', 'product_name', 'product_link',
                        'interest_link', 'interest_link_kind', 'interest_category_id'])->all() : null,
                    'message' => $this->message($rendered, $consent), 'state' => 'preview',
                ]);
                // Prepare casts (including encryption), then insert bounded SQL chunks.
                $delivery->setCreatedAt($stamp)->setUpdatedAt($stamp);
                $inserts[] = $delivery->getAttributes();
                if (count($inserts) === 25) {
                    Delivery::insert($inserts);
                    $inserts = [];
                }
            }
            if ($inserts !== []) {
                Delivery::insert($inserts);
            }

            return ['campaign' => $campaign, 'confirmation_token' => $token];
        }, 3);
    }

    public function confirm(int $campaignId, User $actor, string $token): Campaign
    {
        $actor = $this->administrator($actor);
        $this->installed();

        return DB::transaction(function () use ($campaignId, $actor, $token): Campaign {
            $campaign = Campaign::whereKey($campaignId)->lockForUpdate()->firstOrFail();
            $this->creator($campaign, $actor);
            if (preg_match('/\A[a-f0-9]{64}\z/D', $token) !== 1
                || ! hash_equals($campaign->confirmation_token_hash, hash('sha256', $token))) {
                $this->invalid('confirmation_token', 'token');
            }
            if ($campaign->state !== 'preview') {
                return $campaign;
            }
            if ($campaign->preview_expires_at->lte(now())) {
                $this->invalid('campaign', 'expired');
            }
            $campaign->fill(['state' => 'confirmed', 'confirmed_at' => now()])->save();
            $campaign->deliveries()->where('state', 'preview')->update(['state' => 'queued']);

            return $campaign;
        }, 3);
    }

    /** No queue/default worker is used. This method performs at most one HTTP request. */
    public function process(int $campaignId, User $actor): array
    {
        $actor = $this->administrator($actor);
        $this->installed();
        $delivery = DB::transaction(function () use ($campaignId, $actor): ?Delivery {
            $campaign = Campaign::whereKey($campaignId)->lockForUpdate()->firstOrFail();
            $this->creator($campaign, $actor);
            if ($campaign->state === 'preview') {
                $this->invalid('campaign', 'not_ready');
            }
            if ($campaign->state === 'completed') {
                return null;
            }
            // A previous interrupted request is never retried; only its audit outcome is reconciled.
            $campaign->deliveries()->where('state', 'reserved')->where('reserved_at', '<', now()->subMinutes(5))
                ->update(['state' => 'unknown', 'reason_code' => 'interrupted', 'finished_at' => now()]);
            if ($this->sendExpired($campaign)) {
                $campaign->deliveries()->where('state', 'queued')->update([
                    'state' => 'skipped', 'reason_code' => 'expired', 'finished_at' => now(),
                ]);
                $this->completeIfFinished($campaign);

                return null;
            }
            $delivery = $campaign->deliveries()->where('state', 'queued')->orderBy('id')->lockForUpdate()->first();
            if (! $delivery) {
                $this->completeIfFinished($campaign);

                return null;
            }
            // The same consent row serializes reservations across different campaigns.
            $consent = Consent::whereKey($delivery->consent_id)->lockForUpdate()->first();
            $reason = $this->changedReason($delivery, $consent, $actor);
            if ($reason !== null) {
                $delivery->fill(['state' => 'skipped', 'reason_code' => $reason, 'finished_at' => now()])->save();
                $this->completeIfFinished($campaign);

                return null;
            }
            $delivery->fill(['state' => 'reserved', 'reserved_at' => now(), 'provider_attempted_at' => now()])->save();
            $campaign->fill(['state' => 'processing'])->save();

            return $delivery;
        }, 3);

        if ($delivery !== null) {
            try {
                $this->administrator($actor);
                $consent = $this->publicConsents()->whereKey($delivery->consent_id)->first();
                $reason = $this->changedReason($delivery, $consent, $actor, $delivery->id);
                if ($reason !== null) {
                    $this->finish($delivery, ['state' => 'skipped', 'reason_code' => $reason, 'provider_attempted_at' => null]);
                } else {
                    // Nothing supplied by the client can alter the private snapshotted message or destination.
                    $reference = 'iapiC'.substr(hash('sha256', (string) $delivery->id), 0, 15);
                    $result = $this->sender->send($consent->phone, $delivery->message, $reference);
                    if ($result['state'] === 'suppressed') {
                        $result = ['state' => 'skipped', 'reason_code' => 'provider_unavailable', 'provider_attempted_at' => null];
                    }
                    $this->finish($delivery, $result);
                }
            } catch (\Throwable) {
                // Uncertain HTTP/database outcomes must never re-enter the queued population.
                try {
                    $this->finish($delivery, ['state' => 'unknown']);
                } catch (\Throwable) {
                    // Its durable reservation blocks any automatic retry and counts toward cooldown.
                }
            }
        }

        return $this->progress($campaignId, $actor) + ['lastOutcome' => $delivery?->fresh()?->state];
    }

    public function details(int $campaignId, User $actor): array
    {
        $this->administrator($actor);
        $this->installed();
        $campaign = Campaign::findOrFail($campaignId);
        $deliveries = $campaign->deliveries()->orderBy('id')->get()->map(fn (Delivery $delivery) => [
            'id' => $delivery->id, 'phone' => $delivery->phone, 'order_id' => $delivery->order_id,
            'order_number' => $delivery->order_number, 'order_status' => $delivery->order_status,
            'order_saved_status' => $delivery->order_saved_status, 'interest' => $delivery->interest,
            'state' => $delivery->state, 'reason_code' => $delivery->reason_code,
            'message_preview' => $this->maskedMessage($delivery->message),
            'personalization_context' => $delivery->personalization_context,
            'provider_attempted_at' => $delivery->provider_attempted_at, 'finished_at' => $delivery->finished_at,
            'http_status' => $delivery->http_status, 'provider_code' => $delivery->provider_code,
        ]);

        return ['campaign' => $campaign, 'deliveries' => $deliveries,
            'canConfirm' => (int) $campaign->actor_id === (int) $actor->id && $campaign->state === 'preview' && $campaign->preview_expires_at->gt(now())]
            + app(PreviewTest::class)->details($campaign, $actor) + $this->progress($campaignId, $actor);
    }

    public function testPreview(int $campaignId, User $actor, string $phone, bool $attestation, ?int $sampleDeliveryId = null): \App\Models\SmsMarketingPreviewTest
    {
        return app(PreviewTest::class)->send($campaignId, $actor, $phone, $attestation, $sampleDeliveryId);
    }

    public function progress(int $campaignId, User $actor): array
    {
        $this->administrator($actor);
        $campaign = Campaign::findOrFail($campaignId);
        $counts = array_fill_keys(self::DELIVERY_STATES, 0);
        foreach ($campaign->deliveries()->selectRaw('state, COUNT(*) as n')->groupBy('state')->pluck('n', 'state') as $state => $count) {
            $counts[$state] = (int) $count;
        }
        $counts['total'] = array_sum($counts);
        $stale = $counts['reserved'] > 0 && $campaign->deliveries()->where('state', 'reserved')
            ->where('reserved_at', '<', now()->subMinutes(5))->exists();

        return ['state' => $campaign->state, 'counts' => $counts, 'remaining' => $counts['queued'],
            'sendExpired' => $this->sendExpired($campaign),
            'sendExpiresAt' => $campaign->confirmed_at?->addMinutes($this->sendWindowMinutes($campaign, $counts['total']))->toIso8601String(),
            'sendWindowMinutes' => $this->sendWindowMinutes($campaign, $counts['total']), 'processDelayMs' => self::PROCESS_DELAY_MS,
            'canProcess' => (int) $campaign->actor_id === (int) $actor->id && in_array($campaign->state, ['confirmed', 'processing'], true)
                && ($counts['queued'] > 0 || $stale)];
    }

    private function publicConsents(): Builder
    {
        $owner = app(OwnerReconsent::class)->settings();

        return Consent::where('is_subscribed', true)->whereNotNull('consented_at')->whereNull('withdrawn_at')
            ->where(function ($sources) use ($owner): void {
                $sources->whereIn('source', ['checkout', 'quick_order', 'sales_chat']);
                if ($owner !== null) {
                    $sources->orWhere(fn ($own) => $own->where('source', OwnerReconsent::SOURCE)
                        ->where('phone', $owner['phone'])->where('user_id', $owner['actor_id']));
                }
            })
            ->where('text_version', SmsMarketingConsent::TEXT_VERSION)->whereNotNull('disclosure')
            ->whereExists(function ($event): void {
                $event->selectRaw('1')->from(SmsMarketingConsentEvent::TABLE.' as campaign_consent_proof')
                    ->whereColumn('campaign_consent_proof.sms_marketing_consent_id', 'sms_marketing_consents.id')
                    ->whereColumn('campaign_consent_proof.revision', 'sms_marketing_consents.revision')
                    ->where('campaign_consent_proof.action', 'opt_in');
                foreach (['source', 'source_reference', 'text_version', 'disclosure', 'locale'] as $field) {
                    $event->whereColumn('campaign_consent_proof.'.$field, 'sms_marketing_consents.'.$field);
                }
                $event->where(fn ($proof) => $proof->where('sms_marketing_consents.source', '!=', OwnerReconsent::SOURCE)
                    ->orWhereColumn('campaign_consent_proof.user_id', 'sms_marketing_consents.user_id'));
            });
    }

    /** Select newest across all statuses first, using the authoritative normalized current phone. */
    private function rows(Collection $consents, ?int $ignoreDelivery = null, ?User $actor = null): Collection
    {
        if ($consents->isEmpty()) {
            return collect();
        }
        $wanted = array_fill_keys($consents->pluck('phone')->all(), true);
        $latest = [];
        // Streaming avoids unbounded model hydration and handles every phone format supported by Phone::dial.
        foreach (Order::query()->select(['id', 'phone', 'created_at'])->orderByDesc('created_at')->orderByDesc('id')->cursor() as $order) {
            $phone = Phone::dial($order->phone);
            if ($phone !== null && isset($wanted[$phone])) {
                $latest[$phone] = (int) $order->id;
                unset($wanted[$phone]);
                if ($wanted === []) {
                    break;
                }
            }
        }
        $orders = Order::whereKey(array_values($latest))->with(['items', 'currentNewOpening'])->get()->keyBy('id');
        $hashes = $consents->map(fn (Consent $consent) => $this->phoneHash($consent->phone))->all();
        $cooldowns = Delivery::whereIn('destination_hash', $hashes)->where('provider_attempted_at', '>', now()->subHours(self::COOLDOWN_HOURS))
            ->when($ignoreDelivery !== null, fn ($query) => $query->where('id', '!=', $ignoreDelivery))
            ->selectRaw('destination_hash, MAX(provider_attempted_at) as attempted_at')->groupBy('destination_hash')->pluck('attempted_at', 'destination_hash');

        $productContexts = $this->productContexts($orders, $consents, $latest);
        $interestContexts = $this->interestContexts($orders, $consents, $latest, $productContexts);
        $ownerRenewal = app(OwnerReconsent::class);
        $ownPhone = $actor === null ? null : ($ownerRenewal->settings()['phone'] ?? null);

        return $consents->map(function (Consent $consent) use ($latest, $orders, $cooldowns, $productContexts, $interestContexts, $actor, $ownerRenewal, $ownPhone): ?array {
            $order = $orders->get($latest[$consent->phone] ?? null);
            if (! $order) {
                return null;
            }
            $items = $order->items->sortBy('id')->map(fn ($item) => [$item->product_id, $item->sku, $item->name, (int) $item->qty])->values();
            $interest = $items->map(fn ($item) => ($item[2] ?: $item[1] ?: '—').' × '.$item[3])->implode('; ') ?: '—';
            $last = $cooldowns->get($this->phoneHash($consent->phone));
            if ($actor !== null && $ownPhone === $consent->phone && $ownerRenewal->isOwnPhone($actor, $consent->phone)) {
                $last = null;
            }

            return ['id' => $consent->id, 'consent_id' => $consent->id, 'phone' => $consent->phone,
                'consent_revision' => $consent->revision, 'order_id' => $order->id, 'order_number' => $order->number,
                'order_status' => $order->queueStatus(), 'order_saved_status' => $order->status,
                'order_created_at' => $order->created_at, 'interest' => $interest,
                'consented_at' => $consent->consented_at,
                'interest_signature' => hash('sha256', $items->toJson(JSON_UNESCAPED_UNICODE)),
                'source_reference' => $consent->source_reference, 'eligible' => $last === null,
                'cooldown_until' => $last === null ? null : CarbonImmutable::parse($last, config('app.timezone'))->addHours(self::COOLDOWN_HOURS)]
                + ($productContexts[$consent->id] ?? $this->unavailableProduct('no_product'))
                + $interestContexts[$consent->id];
        })->filter()->values();
    }

    private function productContexts(Collection $orders, Collection $consents, array $latest): array
    {
        $ids = $orders->flatMap(fn (Order $order) => $order->items->pluck('product_id'))->filter()->unique()->values();
        $products = $ids->isEmpty() ? collect() : Product::active()->with('translations')->whereKey($ids)->get()->keyBy('id');
        $slugs = $products->flatMap(fn (Product $product) => $product->translations->pluck('slug'))->filter()->unique()->values();
        $owners = [];
        foreach ($slugs->chunk(500) as $chunk) {
            foreach (Product::active()->with('translations')->whereHas('translations', fn ($q) => $q->whereIn('slug', $chunk))->get() as $product) {
                foreach ($product->translations as $translation) {
                    $owners[(string) $translation->slug][(int) $product->id] = true;
                }
            }
        }
        $result = [];
        foreach ($consents as $consent) {
            $order = $orders->get($latest[$consent->phone] ?? null);
            if (! $order || $order->items->isEmpty()) {
                $result[$consent->id] = $this->unavailableProduct('no_product');
                continue;
            }
            $itemIds = $order->items->pluck('product_id');
            if ($itemIds->contains(fn ($id) => ! $id) || $itemIds->unique()->count() !== 1) {
                $result[$consent->id] = $this->unavailableProduct('ambiguous_product');
                continue;
            }
            $product = $products->get((int) $itemIds->first());
            $locale = in_array($consent->locale, ['ka', 'en'], true) ? $consent->locale : Language::defaultCode();
            $name = $product ? trim((string) $product->translatedValue('name', $locale)) : '';
            $slug = $product ? trim((string) $product->translatedValue('slug', $locale)) : '';
            if (! $product || ! $product->isLive() || $name === '' || $slug === '' || ! Route::has('product')
                || preg_match('/[\x00-\x1f\x7f]/u', $name) || preg_match('~[/\\\\?#]|%2f|%5c~i', $slug)
                || array_keys($owners[$slug] ?? []) !== [(int) $product->id]) {
                $result[$consent->id] = $this->unavailableProduct('product_unavailable');
                continue;
            }
            try {
                $link = $this->canonicalUrl('product', ['slug' => $slug]);
            } catch (ValidationException) {
                $result[$consent->id] = $this->unavailableProduct('product_unavailable');
                continue;
            }
            $result[$consent->id] = ['product_id' => (int) $product->id, 'product_name' => $name, 'product_link' => $link,
                'personalization_ready' => true, 'personalization_reason' => null,
                'product_signature' => hash('sha256', json_encode([$product->id, $locale, $slug, $name], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))];
        }

        return $result;
    }

    private function unavailableProduct(string $reason): array
    {
        return ['product_id' => null, 'product_name' => null, 'product_link' => null,
            'personalization_ready' => false, 'personalization_reason' => $reason, 'product_signature' => null];
    }

    private function interestContexts(Collection $orders, Collection $consents, array $latest, array $products): array
    {
        $ids = $orders->flatMap(fn (Order $order) => $order->items->pluck('product_id'))->filter()->unique()->values();
        $catalog = $ids->isEmpty() ? collect() : Product::active()->whereKey($ids)->get()->keyBy('id');
        $categoryIds = $catalog->pluck('category_id')->filter()->unique()->values();
        $categories = $categoryIds->isEmpty() ? collect() : Category::active()->with('translations')->whereKey($categoryIds)->get()->keyBy('id');
        $slugs = $categories->flatMap(fn (Category $category) => $category->translations->pluck('slug'))->filter()->unique()->values();
        $owners = [];
        foreach ($slugs->chunk(500) as $chunk) {
            foreach (Category::active()->with('translations')->whereHas('translations', fn ($q) => $q->whereIn('slug', $chunk))->get() as $category) {
                foreach ($category->translations as $translation) {
                    $owners[(string) $translation->slug][(int) $category->id] = true;
                }
            }
        }
        $home = $this->canonicalUrl('home', []);
        $result = [];
        foreach ($consents as $consent) {
            $strict = $products[$consent->id] ?? [];
            $link = $home;
            $kind = 'home';
            $categoryId = null;
            if ($strict['personalization_ready'] ?? false) {
                $link = $strict['product_link'];
                $kind = 'product';
            } else {
                $order = $orders->get($latest[$consent->phone] ?? null);
                $itemIds = $order?->items->pluck('product_id')->unique()->values() ?? collect();
                $known = $catalog->only($itemIds->filter()->all());
                $groups = $known->pluck('category_id')->unique();
                if ($itemIds->isNotEmpty() && ! $itemIds->contains(fn ($id) => ! $id) && $known->count() === $itemIds->count()
                    && $groups->count() === 1 && ($category = $categories->get($groups->first())) && Route::has('catalog')) {
                    $locale = in_array($consent->locale, ['ka', 'en'], true) ? $consent->locale : Language::defaultCode();
                    $slug = trim((string) $category->translatedValue('slug', $locale));
                    if ($slug !== '' && ! preg_match('~[/\\\\?#]|%2f|%5c~i', $slug)
                        && array_keys($owners[$slug] ?? []) === [(int) $category->id]) {
                        $link = $this->canonicalUrl('catalog', ['slug' => $slug]);
                        $kind = 'category';
                        $categoryId = (int) $category->id;
                    }
                }
            }
            $result[$consent->id] = ['interest_link' => $link, 'interest_link_kind' => $kind, 'interest_category_id' => $categoryId,
                'interest_link_signature' => hash('sha256', json_encode([$kind, $link, $categoryId, $strict['product_signature'] ?? null], JSON_THROW_ON_ERROR))];
        }

        return $result;
    }

    private function hasProductTokens(string $body): bool
    {
        return str_contains($body, '{product_link}') || str_contains($body, '{product_name}');
    }

    private function withInterestLink(string $body): string
    {
        return str_contains($body, '{product_link}') || str_contains($body, '{interest_link}') || preg_match('~https?://\S+~iu', $body)
            ? $body : $body."\n{interest_link}";
    }

    private function recipientSignature(array $row, string $body): string
    {
        $parts = [$row['interest_signature']];
        if ($this->hasProductTokens($body)) {
            $parts[] = $row['product_signature'];
        }
        if (str_contains($body, '{interest_link}')) {
            $parts[] = $row['interest_link_signature'];
        }

        return count($parts) === 1 ? $parts[0] : hash('sha256', implode('|', $parts));
    }

    private function canonicalUrl(string $route, array $parameters): string
    {
        $origin = rtrim((string) config('app.url'), '/');
        $parts = parse_url($origin);
        $testing = app()->environment('testing');
        if (! is_array($parts) || ! isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || (! $testing && (($parts['scheme'] ?? null) !== 'https'
                || ! in_array(strtolower($parts['host']), ['iapi.ge', 'www.iapi.ge'], true)))
            || (! $testing && isset($parts['port']) && $parts['port'] !== 443)
            || ! in_array($parts['scheme'] ?? null, $testing ? ['http', 'https'] : ['https'], true)) {
            $this->invalid('campaign', 'unavailable');
        }
        $path = route($route, $parameters, false);
        if (! str_starts_with($path, '/') || str_starts_with($path, '//') || preg_match('/[\x00-\x20\x7f]/', $path)) {
            $this->invalid('campaign', 'unavailable');
        }

        return $origin.$path;
    }

    private function changedReason(Delivery $delivery, ?Consent $consent, User $actor, ?int $ignoreDelivery = null): ?string
    {
        if (! $consent || ! $this->publicConsents()->whereKey($consent->id)->where('revision', $delivery->consent_revision)->where('phone', $delivery->phone)->exists()
            || (int) $consent->revision !== (int) $delivery->consent_revision || $consent->phone !== $delivery->phone) {
            return 'consent_changed';
        }
        $row = $this->rows(collect([$consent]), $ignoreDelivery, $actor)->first();
        if (! $row || (int) $row['order_id'] !== (int) $delivery->order_id
            || $row['order_status'] !== $delivery->order_status || $row['order_saved_status'] !== $delivery->order_saved_status) {
            return 'order_changed';
        }
        $campaign = Campaign::findOrFail($delivery->campaign_id);
        if (! $this->matchesDates($row, $campaign->audience_filters ?? [])) {
            return 'date_changed';
        }
        $personalized = $this->hasProductTokens($campaign->body);
        if ($personalized && ! $row['personalization_ready']) {
            return 'product_changed';
        }
        if (! hash_equals($delivery->interest_signature, $this->recipientSignature($row, $campaign->body))) {
            return ($personalized || str_contains($campaign->body, '{interest_link}')) ? 'product_changed' : 'interest_changed';
        }
        if (! $row['eligible']) {
            return 'cooldown';
        }
        if (! $this->sender->ready()) {
            return 'provider_unavailable';
        }

        if ($this->sendExpired(Campaign::findOrFail($delivery->campaign_id))) {
            return 'expired';
        }
        // Last consent read immediately before the provider call, after the targeting/cooldown queries.
        return $this->publicConsents()->whereKey($consent->id)->where('revision', $delivery->consent_revision)
            ->where('phone', $delivery->phone)->exists() ? null : 'consent_changed';
    }

    private function message(string $body, Consent $consent): string
    {
        $url = $this->canonicalUrl('sms-marketing.unsubscribe', ['token' => $consent->withdrawal_token]);
        if (! str_starts_with($url, 'https://') && ! app()->environment('testing')) {
            $this->invalid('campaign', 'unavailable');
        }
        $label = $consent->locale === 'en' ? 'Unsubscribe from promotional SMS: ' : 'სარეკლამო SMS-ების გაუქმება: ';
        $message = $body."\n\nIAPI.GE\n".$label.$url;
        if (mb_strlen($message) > 480) {
            $this->invalid('body', 'body');
        }

        return $message;
    }

    private function maskedMessage(string $message): string
    {
        $lines = explode("\n", $message);
        $footer = array_pop($lines);
        $label = strstr($footer, ': ', true);

        return implode("\n", $lines)."\n".$label.': ['.__('sms_campaigns.withdrawal_placeholder').']';
    }

    private function finish(Delivery $delivery, array $result): void
    {
        DB::transaction(function () use ($delivery, $result): void {
            $campaign = Campaign::whereKey($delivery->campaign_id)->lockForUpdate()->firstOrFail();
            $current = Delivery::whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            if ($current->state !== 'reserved') {
                return;
            }
            $current->fill($result + ['finished_at' => now()])->save();
            $this->completeIfFinished($campaign);
        }, 3);
        try {
            Log::info('Manual SMS campaign recipient outcome.', ['campaign_id' => $delivery->campaign_id,
                'delivery_id' => $delivery->id, 'state' => $result['state']]);
        } catch (\Throwable) {
            // The database audit/reservation remains authoritative.
        }
    }

    private function sendExpired(Campaign $campaign): bool
    {
        return $campaign->confirmed_at !== null && $campaign->confirmed_at->addMinutes($this->sendWindowMinutes($campaign))->lte(now());
    }

    private function sendWindowMinutes(Campaign $campaign, ?int $recipients = null): int
    {
        return min(self::MAX_SEND_WINDOW_MINUTES, max(self::SEND_WINDOW_MINUTES, ($recipients ?? $campaign->deliveries()->count()) + 5));
    }

    private function completeIfFinished(Campaign $campaign): void
    {
        if ($campaign->state !== 'completed' && ! $campaign->deliveries()->whereIn('state', ['preview', 'queued', 'reserved'])->exists()) {
            $campaign->fill(['state' => 'completed', 'completed_at' => now()])->save();
        }
    }

    private function validateStatuses(array $statuses): void
    {
        Validator::make(['statuses' => $statuses], ['statuses' => ['array', 'max:'.count(Order::STATUSES)],
            'statuses.*' => ['string', 'distinct', Rule::in(Order::STATUSES)]])->validate();
    }

    private function dateFilters(array $filters): array
    {
        $data = ['from' => ($filters['from'] ?? '') ?: null, 'to' => ($filters['to'] ?? '') ?: null,
            'date_basis' => $filters['date_basis'] ?? 'order'];
        Validator::make($data, ['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'date_basis' => ['required', Rule::in(['order', 'consent'])]], [
                'from.date_format' => __('sms_campaigns.errors.date_range'), 'to.date_format' => __('sms_campaigns.errors.date_range'),
                'date_basis.in' => __('sms_campaigns.errors.date_basis'),
            ])->validate();
        if ($data['from'] !== null && $data['to'] !== null && $data['from'] > $data['to']) {
            $this->invalid('to', 'date_range');
        }

        return $data;
    }

    private function matchesDates(array $row, array $filters): bool
    {
        $date = ($filters['date_basis'] ?? 'order') === 'consent' ? ($row['consented_at'] ?? null) : ($row['order_created_at'] ?? null);
        if (($filters['from'] ?? null) === null && ($filters['to'] ?? null) === null) {
            return true;
        }
        if ($date === null) {
            return false;
        }
        $day = CarbonImmutable::parse($date, config('app.timezone'))->setTimezone('Asia/Tbilisi')->format('Y-m-d');

        return (($filters['from'] ?? null) === null || $day >= $filters['from'])
            && (($filters['to'] ?? null) === null || $day <= $filters['to']);
    }

    private function creator(Campaign $campaign, User $actor): void
    {
        if ((int) $campaign->actor_id !== (int) $actor->id) {
            throw new AuthorizationException;
        }
    }

    private function administrator(User $actor): User
    {
        $actor = User::find($actor->id);
        if (! $actor?->isAdmin()) {
            throw new AuthorizationException;
        }

        return $actor;
    }

    private function installed(): void
    {
        if (! $this->available()) {
            $this->invalid('campaign', 'unavailable');
        }
    }

    private function phoneHash(string $phone): string
    {
        return hash_hmac('sha256', $phone, (string) config('app.key'));
    }

    private function invalid(string $field, string $key): never
    {
        throw ValidationException::withMessages([$field => __('sms_campaigns.errors.'.$key)]);
    }
}
