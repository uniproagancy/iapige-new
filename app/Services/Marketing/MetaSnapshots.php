<?php

namespace App\Services\Marketing;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Validated aggregate-only cache. Imported and API data use one normalized schema. */
final class MetaSnapshots
{
    private const ACTIONS = [
        'offsite_conversion.fb_pixel_lead','offsite_conversion.fb_pixel_purchase',
        'offsite_conversion.fb_pixel_add_to_cart','offsite_conversion.fb_pixel_initiate_checkout',
        'landing_page_view','onsite_conversion.messaging_conversation_started_7d',
    ];

    public static function day(mixed $v): string
    {
        if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$v) || CarbonImmutable::parse($v)->toDateString() !== $v) {
            throw new InvalidArgumentException('Invalid snapshot day');
        }
        return $v;
    }

    private function string(mixed $v): ?string
    {
        return is_string($v) ? mb_substr($v,0,255) : null;
    }

    private function amount(mixed $v): float
    {
        if (!is_numeric($v) || !is_finite((float)$v) || (float)$v<0 || (float)$v>1000000000) {
            throw new InvalidArgumentException('Invalid metric');
        }
        return (float)$v;
    }

    private function metric(mixed $v): ?float
    {
        return $v === null ? null : $this->amount($v);
    }

    public function row(array $row, bool $product = false): array
    {
        $ad = Attribution::id($row['ad_id'] ?? null);
        $campaign = Attribution::id($row['campaign_id'] ?? null);
        $adset = Attribution::id($row['adset_id'] ?? null);
        if (!$ad || !$campaign || (!$product && !$adset)) {
            throw new InvalidArgumentException('Invalid ad/campaign hierarchy');
        }
        $productId = null;
        if ($product) {
            // Actual Meta breakdown format: numeric retailer id, followed by title.
            if (!is_string($row['product_id'] ?? null) || !preg_match('/^([1-9][0-9]{0,15})(?:,\s.*)?$/Du',$row['product_id'],$m)) {
                throw new InvalidArgumentException('Unverified product ID');
            }
            $productId = (int)$m[1];
        }

        $actions = $row['actions'] ?? [];
        if (!is_array($actions)) throw new InvalidArgumentException('Invalid actions');
        if (array_is_list($actions)) {
            $actions = array_column($actions,'value','action_type');
        }
        $safeActions = [];
        foreach (self::ACTIONS as $action) {
            if (array_key_exists($action,$actions)) {
                $safeActions[$action] = $this->amount($actions[$action]);
            }
        }
        return [
            'campaign_id'=>$campaign,'adset_id'=>$adset,'ad_id'=>$ad,'product_id'=>$productId,
            'campaign_name'=>$this->string($row['campaign_name'] ?? null),
            'adset_name'=>$this->string($row['adset_name'] ?? null),
            'ad_name'=>$this->string($row['ad_name'] ?? null),
            'spend'=>$this->amount($row['spend'] ?? $row['spend_usd'] ?? null),
            'impressions'=>$this->metric($row['impressions'] ?? null),'reach'=>$this->metric($row['reach'] ?? null),
            'frequency'=>$this->metric($row['frequency'] ?? null),
            'outbound_clicks'=>$this->metric(is_array($row['outbound_clicks'] ?? null) ? collect($row['outbound_clicks'])->firstWhere('action_type','outbound_click')['value'] ?? null : ($row['outbound_clicks'] ?? null)),
            'inline_link_clicks'=>$this->metric($row['inline_link_clicks'] ?? null),
            'actions'=>$safeActions,
        ];
    }

    private function secondaryRows(array $data,string $account): array
    {
        if (!is_array($data['brand_proofs']??null) || count($data['brand_proofs'])>(int)config('marketing.secondary_metadata_limit')) {
            throw new InvalidArgumentException('Secondary Meta snapshot requires bounded brand metadata');
        }
        $proofs=[];
        foreach ($data['brand_proofs'] as $proof) {
            $id=Attribution::id($proof['id']??null);
            if (!$id || isset($proofs[$id])) throw new InvalidArgumentException('Invalid secondary ad metadata');
            $proofs[$id]=$proof;
        }
        $check=static function(array $row,mixed $id)use($proofs,$account):bool{
            if (!Attribution::id($id)) return false;
            $proof=$proofs[$id]??[];
            $set=Attribution::id($row['adset_id']??null);
            $campaign=Attribution::id($row['campaign_id']??null);
            if (!$set || !$campaign || ($proof['account_id']??null)!==$account || ($proof['campaign_id']??null)!==$campaign || ($proof['adset_id']??null)!==$set
                || (isset($proof['adset']) && ($proof['adset']['id']??null)!==$set)) return false;
            $creative=$proof['creative']??[];
            $pages=[];
            if (isset($creative['object_story_spec']['page_id'])) $pages[]=$creative['object_story_spec']['page_id'];
            foreach (['object_story_id','effective_object_story_id'] as $key) {
                if (is_string($creative[$key]??null) && preg_match('/^([0-9]+)_[0-9]+$/D',$creative[$key],$m)) $pages[]=$m[1];
            }
            if (!$pages || array_values(array_unique($pages))!==[config('marketing.secondary_page')]) return false;
            $pixel=$proof['adset']['promoted_object']['pixel_id']??null;
            return $pixel===null || (Attribution::id($pixel) && $pixel===config('marketing.secondary_pixel'));
        };
        $data['active_ads']=array_values(array_filter($data['active_ads'],fn($r)=>$check($r,$r['id']??null)));
        foreach ($data['periods'] as &$period) {
            if (!is_array($period['ads']??null)) throw new InvalidArgumentException('Malformed secondary insights');
            $completeRows=count($period['ads']);
            $period['ads']=array_values(array_filter($period['ads'],fn($r)=>$check($r,$r['ad_id']??null)));
            $period['brand_coverage']=['included'=>count($period['ads']),'excluded'=>$completeRows-count($period['ads'])];
            $allowed=array_column($period['ads'],null,'ad_id');
            foreach (['products','tree_product_breakdown'] as $key) if (isset($period[$key])) {
                if (!is_array($period[$key])) throw new InvalidArgumentException('Malformed secondary breakdown');
                $period[$key]=array_values(array_filter($period[$key],function($r)use($check,$allowed){
                    $id=$r['ad_id']??null;
                    if (!Attribution::id($id) || !isset($allowed[$id])) return false;
                    return $check($r+['adset_id'=>$allowed[$id]['adset_id']],$id);
                }));
            }
            $period['product_scope']='verified IAPI ads only; breakdown may be incomplete';
        }
        unset($period);
        return $data;
    }

    public function store(array $data, string $source, array $fxRates = []): int
    {
        $account = Attribution::id($data['account_id'] ?? null);
        $currency = $data['currency'] ?? null;
        if (!$account || !in_array($account,config('marketing.accounts',[]),true)
            || !is_string($currency) || !preg_match('/^[A-Z]{3}$/D',$currency)
            || !in_array($source,['connector-import','marketing-api'],true)
            || !is_array($data['periods'] ?? null) || count($data['periods'])>60
            || !is_array($data['active_ads'] ?? null) || count($data['active_ads'])>20000) {
            throw new InvalidArgumentException('Snapshot not authorized or invalid');
        }
        if ($account===config('marketing.secondary_account')) $data=$this->secondaryRows($data,$account);
        $observed = CarbonImmutable::parse($data['captured_at']);
        if ($observed->isAfter(now()->addMinutes(5))) throw new InvalidArgumentException('Snapshot time is in the future');
        $observed = $observed->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
        $timezone = $data['account_timezone'] ?? 'unverified';
        if (!is_string($timezone) || strlen($timezone)>64 || ($timezone!=='unverified' && !in_array($timezone,timezone_identifiers_list(),true))) {
            throw new InvalidArgumentException('Invalid account timezone');
        }
        $active = [];
        foreach ($data['active_ads'] as $row) {
            $id = Attribution::id($row['id'] ?? null);
            $campaign=Attribution::id($row['campaign_id'] ?? null);
            $adset=Attribution::id($row['adset_id'] ?? null);
            if (!$id || !$campaign || !$adset || isset($active[$id])) throw new InvalidArgumentException('Invalid active ads');
            $meta = array_intersect_key($row,array_flip(['goal','custom_event_type','product_set_id','product_set_name','product_set_count','learning_status','advantage_audience']));
            if ($account===config('marketing.secondary_account')) $meta['brand_verified']=true;
            if($meta!==[]) $meta['observed_at']=$observed;
            $active[$id]=['ad_id'=>$id,'account_id'=>$account,'campaign_id'=>$campaign,'adset_id'=>$adset,
                'name'=>$this->string($row['name'] ?? null),'campaign_name'=>$this->string($row['campaign_name'] ?? null),
                'effective_status'=>$this->string($row['effective_status'] ?? $row['status'] ?? 'ACTIVE'),
                'metadata'=>json_encode($meta,JSON_THROW_ON_ERROR),'observed_at'=>$observed];
        }
        $periods=[];
        $historical=[];
        foreach ($data['periods'] as $period) {
            $from=self::day($period['since'] ?? null);$to=self::day($period['until'] ?? null);
            if ($from>$to || CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to))>90 || !is_array($period['ads'] ?? null) || count($period['ads'])>30000) {
                throw new InvalidArgumentException('Invalid snapshot period');
            }
            $ads=[];
            foreach ($period['ads'] as $row) {
                $r=$this->row($row);
                if (isset($ads[$r['ad_id']])) throw new InvalidArgumentException('Duplicate ad rows in snapshot');
                $ads[$r['ad_id']]=$r;
                if(isset($historical[$r['ad_id']]) && ($historical[$r['ad_id']]['campaign_id']!==$r['campaign_id'] || $historical[$r['ad_id']]['adset_id']!==$r['adset_id'])) throw new InvalidArgumentException('Historical ad lineage mismatch');
                $historical[$r['ad_id']]=['ad_id'=>$r['ad_id'],'account_id'=>$account,'campaign_id'=>$r['campaign_id'],'adset_id'=>$r['adset_id'],
                    'name'=>$r['ad_name'],'campaign_name'=>$r['campaign_name'],'effective_status'=>null,'metadata'=>null,'observed_at'=>$observed];
            }
            $productsRaw=$period['products'] ?? $period['tree_product_breakdown'] ?? null;
            $products=null;$scope=null;
            if ($productsRaw!==null) {
                if (!is_array($productsRaw) || count($productsRaw)>50000) throw new InvalidArgumentException('Invalid product breakdown');
                $products=[];
                foreach($productsRaw as $row) {
                    $r=$this->row($row,true);
                    $key=$r['ad_id'].':'.$r['product_id'];
                    if (isset($products[$key])) throw new InvalidArgumentException('Duplicate product/ad rows');
                    if (isset($ads[$r['ad_id']]) && $ads[$r['ad_id']]['campaign_id']!==$r['campaign_id']) throw new InvalidArgumentException('Product campaign mismatch');
                    $products[$key]=$r;
                }
                $scope=isset($period['tree_product_breakdown']) && $account!==config('marketing.secondary_account')?'tree campaign only; breakdown may be incomplete':($period['product_scope'] ?? 'all requested ads; breakdown may be incomplete');
            }
            $rate=$from===$to ? ($fxRates[$from] ?? null) : null;
            $periods[]=['period_start'=>$from,'day'=>$to,'account_id'=>$account,'currency'=>$currency,'account_timezone'=>$timezone,'source'=>$source,
                'observed_at'=>$observed,'partial'=>(bool)($period['partial'] ?? true),'fx_rate'=>$rate,
                'campaigns'=>json_encode(isset($period['brand_coverage']) ? ['brand_coverage'=>$period['brand_coverage']] : [],JSON_THROW_ON_ERROR), 'ads'=>json_encode(array_values($ads),JSON_THROW_ON_ERROR),
                'products'=>$products!==null?json_encode(array_values($products),JSON_THROW_ON_ERROR):null,'product_scope'=>$this->string($scope)];
        }

        return DB::transaction(function()use($account,$active,$historical,$periods,$observed):int {
            // Reject contradictory known lineage; never remap an ad to a different account/campaign.
            foreach ($active+$historical as $id=>$row) {
                $known=DB::table('marketing_ad_dimensions')->where('ad_id',$id)->first();
                if ($known && ($known->account_id!==$account || $known->campaign_id!==$row['campaign_id'] || $known->adset_id!==$row['adset_id'])) {
                    throw new InvalidArgumentException('Ad lineage differs from known identity');
                }
                if (isset($active[$id]) && isset($historical[$id])
                    && ($row['campaign_id']!==$historical[$id]['campaign_id'] || $row['adset_id']!==$historical[$id]['adset_id'])) {
                    throw new InvalidArgumentException('Ad lineage inconsistent within snapshot');
                }
                if (!$known || isset($active[$id]) && $known->observed_at<=$observed) {
                    // Active metadata may omit display name; keep the actual historical name where present.
                    $row['name'] ??= $historical[$id]['name'] ?? $known->name ?? null;
                    $row['campaign_name'] ??= $historical[$id]['campaign_name'] ?? $known->campaign_name ?? null;
                    if ($row['metadata']==='[]' && $known?->metadata) $row['metadata']=$known->metadata;
                    DB::table('marketing_ad_dimensions')->updateOrInsert(['ad_id'=>$id],$row);
                }
            }
            // Only the latest verified complete active-list snapshot may age out older active ads.
            $last=DB::table('marketing_ad_dimensions')->where('account_id',$account)->where('effective_status','ACTIVE')->max('observed_at');
            if ($last===null || $last<=$observed) {
                DB::table('marketing_ad_dimensions')->where('account_id',$account)->where('effective_status','ACTIVE')
                    ->whereNotIn('ad_id',array_keys($active))->where('observed_at','<=',$observed)->update(['effective_status'=>'NOT_IN_ACTIVE_LIST','observed_at'=>$observed]);
            }
            foreach($periods as $row) {
                $key=array_intersect_key($row,array_flip(['period_start','day','account_id']));
                $known=DB::table('marketing_meta_daily')->where($key)->first();
                if (!$known || $known->observed_at<=$observed) DB::table('marketing_meta_daily')->updateOrInsert($key,$row);
            }
            return count($periods);
        });
    }
}
