<?php

namespace App\Services\Marketing;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/** Stores only verified Meta dimensions; never stores click IDs, raw URLs, or contact data. */
final class Attribution
{
    private const KEY = 'iapi_marketing_touch_v1';

    public function active(): bool
    {
        return (bool) config('marketing.enabled');
    }

    private function allowed(Request $request): bool
    {
        return $this->active() && $request->hasSession()
            && $request->cookie('cookie_consent') === 'all'
            && ! ($request->user()?->isStaff() || $request->user()?->isCourier())
            && ! $this->bot($request->userAgent());
    }

    private function bot(?string $agent): bool
    {
        return ! $agent || preg_match('/bot|crawl|spider|slurp|facebookexternalhit|facebookcatalog|headless|preview|monitor|curl|wget|python-requests|guzzle|lighthouse|met[aA]-externalagent/i', $agent);
    }

    /** Never cast long Meta IDs to floating point or accept arrays/partial/unknown chains. */
    public static function id(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[1-9][0-9]{5,31}$/D', $value) ? $value : null;
    }

    public function observe(Request $request, ?array $values = null): void
    {
        if (! $this->active() || ! $request->hasSession()) {
            return;
        }
        if (! $this->allowed($request)) {
            $request->session()->forget(self::KEY);
            return;
        }

        $input = $values ?? $request->query();
        if (! is_string($input['utm_source'] ?? null) || ! in_array(strtolower($input['utm_source']), ['facebook','instagram','meta','fb','ig'], true)
            || ! is_string($input['utm_medium'] ?? null) || ! in_array(strtolower($input['utm_medium']), ['cpc','paid_social','paid'], true)) {
            return;
        }
        $campaign = self::id($input['utm_id'] ?? null);
        $ad = self::id($input['utm_content'] ?? null);
        $adset = self::id($input['utm_term'] ?? null);
        if (! $campaign || ! $ad || ! $adset) {
            return;
        }

        $this->safely(function () use ($request, $campaign, $adset, $ad): void {
            $dimension = DB::table('marketing_ad_dimensions')->where('ad_id', $ad)
                ->where('adset_id', $adset)->where('campaign_id', $campaign)->first();
            if (! $dimension || ! in_array($dimension->account_id, config('marketing.accounts', []), true)) {
                return;
            }
            $touch = ['account_id'=>$dimension->account_id,'campaign_id'=>$campaign,'adset_id'=>$adset,'ad_id'=>$ad,'touched_at'=>now()->toIso8601String()];
            $old = $this->current($request);
            if (($old['last']['ad_id'] ?? null) === $ad) {
                return; // revisit with same paid params does not manufacture more touches
            }
            $request->session()->put(self::KEY, ['first'=>$old['first'] ?? $touch,'last'=>$touch]);
        });
    }

    public function current(Request $request): ?array
    {
        if (! $this->allowed($request)) {
            return null;
        }
        $state = $request->session()->get(self::KEY);
        if (! is_array($state) || ! is_array($state['last'] ?? null)) {
            return null;
        }
        try {
            $last = CarbonImmutable::parse($state['last']['touched_at']);
            if ($last->isFuture() || $last->lt(now()->subDays((int) config('marketing.touch_days', 30)))) {
                $request->session()->forget(self::KEY);
                return null;
            }
            $first = CarbonImmutable::parse($state['first']['touched_at'] ?? $state['last']['touched_at']);
            if ($first->lt(now()->subDays((int) config('marketing.touch_days', 30)))) {
                $state['first'] = $state['last'];
            }
        } catch (\Throwable) {
            return null;
        }
        return $state;
    }

    public function snapshot(string $type, int $id, Request $request): void
    {
        $this->safely(function () use ($type, $id, $request): void {
            $state = $this->current($request);
            $touch = $state['last'] ?? null;
            // Explicit unknown row freezes the state at original lead/order creation.
            DB::table('marketing_attributions')->insertOrIgnore([
                'subject_type'=>$type, 'subject_id'=>$id,
                'account_id'=>$touch['account_id'] ?? null,'campaign_id'=>$touch['campaign_id'] ?? null,
                'adset_id'=>$touch['adset_id'] ?? null,'ad_id'=>$touch['ad_id'] ?? null,
                'touched_at'=>isset($touch['touched_at']) ? CarbonImmutable::parse($touch['touched_at'])->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s') : null,
                'first_touch'=>isset($state['first']) ? json_encode($state['first'], JSON_THROW_ON_ERROR) : null,
                'created_at'=>now(),'updated_at'=>now(),
            ]);
        });
    }

    public function copyLead(int $lead, int $order): void
    {
        $this->safely(function () use ($lead, $order): void {
            $source = DB::table('marketing_attributions')->where('subject_type','lead')->where('subject_id',$lead)->first();
            DB::table('marketing_attributions')->insertOrIgnore([
                'subject_type'=>'order','subject_id'=>$order,
                'account_id'=>$source->account_id ?? null,'campaign_id'=>$source->campaign_id ?? null,
                'adset_id'=>$source->adset_id ?? null,'ad_id'=>$source->ad_id ?? null,
                'touched_at'=>$source->touched_at ?? null,'first_touch'=>$source->first_touch ?? null,
                'created_at'=>now(),'updated_at'=>now(),
            ]);
        });
    }

    public function productView(int $product, Request $request): void
    {
        if (! $this->allowed($request) || ! $request->isMethod('GET')) {
            return;
        }
        $marker='iapi_marketing_view_'.$product;
        if ($request->attributes->get($marker)) return;
        $request->attributes->set($marker,true);
        $this->safely(function () use ($product, $request): void {
            $touch = $this->current($request)['last'] ?? [];
            $key = ['day'=>now('Asia/Tbilisi')->toDateString(), 'product_id'=>$product,'ad_id'=>$touch['ad_id'] ?? ''];
            DB::table('marketing_daily_views')->insertOrIgnore($key + [
                'account_id'=>$touch['account_id'] ?? '', 'campaign_id'=>$touch['campaign_id'] ?? '', 'adset_id'=>$touch['adset_id'] ?? '', 'views'=>0,
            ]);
            DB::table('marketing_daily_views')->where($key)->increment('views');
        });
    }

    private function safely(callable $operation): void
    {
        if (! $this->active()) {
            return;
        }
        try {
            // Feature flag may be switched on before migration; storefront must still work.
            if (Schema::hasTable('marketing_attributions')) {
                $operation();
            }
        } catch (\Throwable $error) {
            // No exception message (may contain local SQL or values); analytics must be fail-open.
            Log::warning('IAPI marketing capture skipped', ['error_type'=>get_class($error)]);
        }
    }
}
