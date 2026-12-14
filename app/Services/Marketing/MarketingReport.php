<?php

namespace App\Services\Marketing;

use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class MarketingReport
{
    public function __construct(private CostCoverage $costs) {}

    private function counters(): array
    {
        return ['spend'=>0.0,'impressions'=>0,'landing'=>0,'lead'=>0,'purchase'=>0,'checkout'=>0,'cart'=>0,'link_clicks'=>null,'link_clicks_missing'=>false];
    }

    private function metaAdd(array &$target,array $row): void
    {
        $target['spend']+=(float)$row['spend'];$target['impressions']+=(int)($row['impressions']??0);
        if (isset($row['inline_link_clicks']) && is_numeric($row['inline_link_clicks'])) {
            $target['link_clicks']=($target['link_clicks']??0)+(int)$row['inline_link_clicks'];
        } else {
            $target['link_clicks_missing']=true;
        }
        foreach(['landing'=>'landing_page_view','lead'=>'offsite_conversion.fb_pixel_lead','purchase'=>'offsite_conversion.fb_pixel_purchase',
            'checkout'=>'offsite_conversion.fb_pixel_initiate_checkout','cart'=>'offsite_conversion.fb_pixel_add_to_cart'] as $key=>$action) {
            $target[$key]+=(float)($row['actions'][$action]??0);
        }
    }

    private function readMeta(string $from,string $to,string $account): array
    {
        $exact=DB::table('marketing_meta_daily')->where('account_id',$account)->where('period_start',$from)->where('day',$to)->first();
        // Exact period is authoritative. Otherwise only disjoint actual daily rows; no overlapping interval sums.
        $rows=$exact?collect([$exact]):DB::table('marketing_meta_daily')->where('account_id',$account)->whereBetween('day',[$from,$to])
            ->whereColumn('period_start','day')->orderBy('day')->get();
        if ($account===config('marketing.secondary_account')) {
            $rows=$rows->filter(fn($r)=>isset(json_decode($r->campaigns??'[]',true,512,JSON_THROW_ON_ERROR)['brand_coverage']));
        }
        $tot=$this->counters();$campaigns=[];$ads=[];$products=[];$coveredDays=0;$partial=false;$gel=0.0;$gelComplete=true;
        $defaultCurrency=null;$productsAvailable=false;$scopes=[];$sources=[];$brand=null;
        foreach ($rows as $snap) {
            $defaultCurrency??=$snap->currency;
            if ($snap->currency!==$defaultCurrency) { $gelComplete=false;continue; }
            $coveredDays+=(int)CarbonImmutable::parse($snap->period_start)->diffInDays(CarbonImmutable::parse($snap->day))+1;
            $partial=$partial || (bool)$snap->partial;
            $sources[$snap->source]=true;
            if ($account===config('marketing.secondary_account')) {
                $coverage=json_decode($snap->campaigns??'[]',true,512,JSON_THROW_ON_ERROR)['brand_coverage']??null;
                if ($coverage===null) continue; // Never display legacy unfiltered secondary cache.
                $brand??=['included'=>0,'excluded'=>0];
                foreach ($brand as $key=>$count) $brand[$key]+=(int)($coverage[$key]??0);
            }
            $localSpend=0;
            foreach(json_decode($snap->ads??'[]',true,512,JSON_THROW_ON_ERROR) as $row) {
                $localSpend+=$row['spend'];$this->metaAdd($tot,$row);
                $c=$row['campaign_id'];$ad=$row['ad_id'];
                $campaigns[$c]??=$this->counters()+['id'=>$c,'name'=>$row['campaign_name']];
                $ads[$ad]??=$this->counters()+['id'=>$ad,'name'=>$row['ad_name'],'campaign_id'=>$c,'adset_id'=>$row['adset_id']];
                $this->metaAdd($campaigns[$c],$row);$this->metaAdd($ads[$ad],$row);
            }
            if ($snap->currency==='GEL') $gel+=$localSpend;
            elseif ($snap->currency==='USD' && $snap->fx_rate!==null) $gel+=$localSpend*(float)$snap->fx_rate;
            else $gelComplete=false;
            if ($snap->products!==null) {
                $productsAvailable=true;$scopes[$snap->product_scope??'unavailable']=true;
                foreach(json_decode($snap->products,true,512,JSON_THROW_ON_ERROR) as $row) {
                    $pid=(int)$row['product_id'];
                    $products[$pid]??=$this->counters()+['campaign_ids'=>[]];
                    $this->metaAdd($products[$pid],$row);$products[$pid]['campaign_ids'][$row['campaign_id']]=true;
                }
            }
        }
        $days=(int)CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to))+1;
        $active=DB::table('marketing_ad_dimensions')->where('account_id',$account)->where('effective_status','ACTIVE')->orderBy('campaign_name')
            ->get(['ad_id','campaign_id','adset_id','name','campaign_name','metadata','observed_at']);
        if ($account===config('marketing.secondary_account')) $active=$active->filter(fn($r)=>(json_decode($r->metadata??'[]',true,512,JSON_THROW_ON_ERROR)['brand_verified']??false)===true)->values();
        return ['available'=>$rows->isNotEmpty(),'total'=>$tot,'currency'=>$defaultCurrency,'gel'=>$gelComplete && $coveredDays===$days && $rows->isNotEmpty()?round($gel,2):null,
            'campaigns'=>$campaigns,'ads'=>$ads,'products'=>$products,'products_available'=>$productsAvailable,'product_scopes'=>array_keys($scopes),
            'covered_days'=>$coveredDays,'days'=>$days,'partial'=>$partial,'observed_at'=>$rows->max('observed_at'),
            'brand_coverage'=>$brand,'sources'=>array_keys($sources),'account_timezone'=>$rows->first()?->account_timezone,'active'=>$active];
    }

    public function report(string $from,string $to,string $account): array
    {
        $start=CarbonImmutable::parse($from,'Asia/Tbilisi')->startOfDay()->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
        $end=CarbonImmutable::parse($to,'Asia/Tbilisi')->startOfDay()->addDay()->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
        $exclude=config('marketing.excluded_orders',[]);
        $meta=$this->readMeta($from,$to,$account);
        $paid=DB::table('orders as o')->leftJoin('marketing_attributions as a',fn($j)=>$j->on('o.id','=','a.subject_id')->where('a.subject_type','order'))
            ->whereNull('o.deleted_at')->where('o.status','!=',Order::CANCELLED)->where('o.is_paid',true)->whereNotNull('o.paid_at')
            ->where('o.paid_at','>=',$start)->where('o.paid_at','<',$end)->whereNotIn('o.number',$exclude)
            ->get(['o.id','o.total','o.subtotal','a.account_id','a.campaign_id','a.adset_id','a.ad_id']);
        $paidIds=$paid->pluck('id')->all();$cost=$this->costs->forPaidOrders($paidIds);
        $crm=['paid'=>$paid->count(),'revenue_cents'=>0,'attributed'=>0,'attributed_revenue_cents'=>0,'unknown'=>0,'other_account'=>0,
            'known_acquisition_orders'=>0,'known_acquisition_cents'=>0,'covered_sales_cents'=>0,'complete_direct_cost_orders'=>0,'covered_direct_margin_cents'=>0,
            'leads'=>0,'cohort_paid'=>0,'cohort_cancelled'=>0,'cohort_unanswered'=>0,'cohort_closed'=>0,'cohort_open'=>0,'cohort_unknown'=>0];
        $campaignCrm=[];$adCrm=[];$products=[];
        foreach($paid as $order) {
            $cents=(int)round((float)$order->total*100);$crm['revenue_cents']+=$cents;
            if ($order->account_id===$account && $order->campaign_id) {
                ++$crm['attributed'];$crm['attributed_revenue_cents']+=$cents;
                foreach([&$campaignCrm,&$adCrm] as $i=>&$bucket) {
                    $key=$i===0?$order->campaign_id:$order->ad_id;
                    if(!$key)continue;
                    $bucket[$key]??=['paid'=>0,'revenue_cents'=>0,'leads'=>0,'cohort_paid'=>0];
                    ++$bucket[$key]['paid'];$bucket[$key]['revenue_cents']+=$cents;
                }
                unset($bucket);
            } elseif($order->account_id) ++$crm['other_account'];
            else ++$crm['unknown'];
            $c=$cost['by_order'][$order->id]??null;
            if ($c && $c['lines']>0 && $c['lines']===$c['known_lines']) {
                ++$crm['known_acquisition_orders'];$crm['known_acquisition_cents']+=$c['known_cost_cents'];$crm['covered_sales_cents']+=(int)round((float)$order->subtotal*100);
                if ($c['courier_cents']!==null && $c['other_cents']!==null) {
                    ++$crm['complete_direct_cost_orders'];
                    $crm['covered_direct_margin_cents']+=$cents-$c['known_cost_cents']-$c['courier_cents']-$c['other_cents'];
                }
            }
        }

        // Lead cohort uses original CallbackRequest ID. Linked orders are not second leads.
        $leads=DB::table('callback_requests as l')->leftJoin('orders as o','o.id','=','l.order_id')
            ->leftJoin('marketing_attributions as a',fn($j)=>$j->on('l.id','=','a.subject_id')->where('a.subject_type','lead'))
            ->where('l.created_at','>=',$start)->where('l.created_at','<',$end)
            ->where(fn($q)=>$q->whereNull('o.number')->orWhereNotIn('o.number',$exclude))
            ->get(['l.id','l.product_id','l.status as lead_status','l.order_id','o.status as order_status','o.is_paid','o.paid_at','o.deleted_at',
                'a.account_id','a.campaign_id','a.ad_id']);
        $baseProduct=['lead'=>0,'cohort_paid'=>0,'cancelled'=>0,'unanswered'=>0,'closed'=>0,'open'=>0,'unknown'=>0,'paid_orders'=>0,'revenue_cents'=>0,'ad_paid_orders'=>0,'ad_revenue_cents'=>0,'ad_leads'=>0,'ad_cohort_paid'=>0,'views'=>null,'ad_views'=>null,'meta'=>null];
        foreach($leads as $l) {
            ++$crm['leads'];
            $status=match(true) {
                $l->order_status===Order::CANCELLED || $l->deleted_at!==null=>'cancelled',
                (bool)$l->is_paid && $l->paid_at!==null=>'paid',
                $l->order_status===Order::NOANSWER=>'unanswered',
                in_array($l->order_status,Order::STATUSES,true)=>'open',
                $l->order_id!==null && $l->order_status===null=>'unknown',
                $l->lead_status==='closed'=>'closed',
                in_array($l->lead_status,['new','called'],true)=>'open',
                default=>'unknown',
            };
            ++$crm['cohort_'.$status];
            if ($l->product_id) {
                $pid=(int)$l->product_id;$products[$pid]??=$baseProduct;++$products[$pid]['lead'];
                ++$products[$pid][$status==='paid'?'cohort_paid':$status];
                if ($l->account_id===$account && $l->campaign_id) { ++$products[$pid]['ad_leads']; if ($status==='paid') ++$products[$pid]['ad_cohort_paid']; }
            }
            if($l->account_id===$account && $l->campaign_id) {
                foreach([&$campaignCrm,&$adCrm] as $i=>&$bucket) {
                    $key=$i===0?$l->campaign_id:$l->ad_id;
                    if(!$key)continue;
                    $bucket[$key]??=['paid'=>0,'revenue_cents'=>0,'leads'=>0,'cohort_paid'=>0];
                    ++$bucket[$key]['leads'];if($status==='paid')++$bucket[$key]['cohort_paid'];
                }
                unset($bucket);
            }
        }
        if($paidIds) {
            // A multi-line product in one order is counted as one paid order per product, not multiple orders.
            foreach(DB::table('order_items')->whereIn('order_id',$paidIds)->whereNotNull('product_id')
                ->selectRaw('product_id, COUNT(DISTINCT order_id) AS paid_orders, SUM(sum) AS revenue')->groupBy('product_id')->get() as $row) {
                $pid=(int)$row->product_id;$products[$pid]??=$baseProduct;
                $products[$pid]['paid_orders']=(int)$row->paid_orders;$products[$pid]['revenue_cents']=(int)round((float)$row->revenue*100);
            }
        }
        $attributedIds=$paid->filter(fn($o)=>$o->account_id===$account && $o->campaign_id)->pluck('id')->all();
        if($attributedIds) {
            foreach(DB::table('order_items')->whereIn('order_id',$attributedIds)->whereNotNull('product_id')
                ->selectRaw('product_id, COUNT(DISTINCT order_id) AS paid_orders, SUM(sum) AS revenue')->groupBy('product_id')->get() as $row) {
                $pid=(int)$row->product_id;$products[$pid]??=$baseProduct;
                $products[$pid]['ad_paid_orders']=(int)$row->paid_orders;$products[$pid]['ad_revenue_cents']=(int)round((float)$row->revenue*100);
            }
        }
        $views=DB::table('marketing_daily_views')->whereBetween('day',[$from,$to]);
        $viewFirst=DB::table('marketing_daily_views')->min('day');
        $siteViews=(clone $views)->exists()?(int)(clone $views)->sum('views'):null;
        $attributionFirst=DB::table('marketing_attributions')->where('subject_type','order')->whereNotNull('ad_id')->min('created_at');
        foreach((clone $views)->selectRaw('product_id,SUM(views) AS views')->groupBy('product_id')->get() as $row) {
            $pid=(int)$row->product_id;$products[$pid]??=$baseProduct;$products[$pid]['views']=(int)$row->views;
        }
        foreach((clone $views)->where('account_id',$account)->where('ad_id','!=','')->selectRaw('product_id,SUM(views) AS views')->groupBy('product_id')->get() as $row) {
            $pid=(int)$row->product_id;$products[$pid]??=$baseProduct;$products[$pid]['ad_views']=(int)$row->views;
        }
        foreach($meta['products'] as $pid=>$metrics) {$products[$pid]??=$baseProduct;$products[$pid]['meta']=$metrics;}
        foreach($products as $pid=>&$p) {
            $p['id']=$pid;$c=$cost['by_product'][$pid]??null;$p['cost']=$c;
            $p['gross_cents']=$c && $c['lines']>0 && $c['known_lines']===$c['lines']?$c['sales_cents']-$c['known_cost_cents']:null;
        }
        unset($p);

        if($products && Schema::hasTable('products')) {
            foreach(array_chunk(array_keys($products),500) as $ids) {
                $q=DB::table('products as p')->whereIn('p.id',$ids)->whereNull('p.deleted_at');
                if(Schema::hasTable('product_translations')) {
                    $q->leftJoin('product_translations as pt',fn($j)=>$j->on('p.id','=','pt.product_id')->where('pt.locale','ka'));
                }
                if(Schema::hasTable('category_translations')) {
                    $q->leftJoin('category_translations as ct',fn($j)=>$j->on('p.category_id','=','ct.category_id')->where('ct.locale','ka'));
                }
                $columns=['p.id','p.sku','p.stock','p.price','p.category_id','p.status'];
                if(Schema::hasTable('product_translations'))$columns[]='pt.name as product_name';
                if(Schema::hasTable('category_translations'))$columns[]='ct.name as category_name';
                foreach($q->get($columns) as $p) $products[(int)$p->id]['catalog']=(array)$p;
            }
        }
        uasort($products,fn($a,$b)=>(($b['meta']['spend']??0)<=>($a['meta']['spend']??0))?:($b['lead']<=>$a['lead'])?:($b['views']<=>$a['views']));
        $lowExposure=array_values(array_filter($products,fn($p)=>($p['catalog']['status']??null)==='active' && ($p['catalog']['stock']??0)>0 && isset($p['meta']) && $p['meta']['impressions']>0));
        usort($lowExposure,fn($a,$b)=>$a['meta']['impressions']<=>$b['meta']['impressions']);
        $bank=app(BankReviewAggregate::class)->forPaidOrders($paidIds);
        $cohortMature=CarbonImmutable::parse($to,'Asia/Tbilisi')->endOfDay()->lt(now('Asia/Tbilisi')->subDays(30));
        return compact('meta','crm','campaignCrm','adCrm','cost','products','lowExposure','viewFirst','cohortMature','bank','siteViews','attributionFirst');
    }
}
