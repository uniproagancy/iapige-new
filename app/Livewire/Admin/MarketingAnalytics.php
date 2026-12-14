<?php

namespace App\Livewire\Admin;

use App\Services\Marketing\MarketingReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

final class MarketingAnalytics extends Component
{
    #[Url(except:'')]
    public string $from='';
    #[Url(except:'')]
    public string $to='';
    #[Url(except:'')]
    public string $account='';
    public string $search='';
    public string $productSort='clicks';
    public string $productFilter='all';
    #[Locked]
    public string $appliedFrom='';
    #[Locked]
    public string $appliedTo='';
    #[Locked]
    public string $appliedAccount='';

    private function owner(): void
    {
        Gate::authorize('owner');
        abort_unless(config('marketing.enabled'),404);
    }

    public function mount(): void
    {
        $this->owner();
        $today=now('Asia/Tbilisi')->toDateString();
        $this->from=$this->from?:$today;$this->to=$this->to?:$this->from;
        $this->account=$this->account?:((string)(config('marketing.accounts')[0]??''));
        $this->apply();
    }

    public function apply(): void
    {
        $this->owner();
        $this->validate(['from'=>['required','date_format:Y-m-d'],'to'=>['required','date_format:Y-m-d','after_or_equal:from','before_or_equal:'.now('Asia/Tbilisi')->toDateString()],
            'account'=>['required',Rule::in(config('marketing.accounts',[]))], 'search'=>['string','max:120']]);
        if (CarbonImmutable::parse($this->from)->diffInDays(CarbonImmutable::parse($this->to))>89) {
            throw \Illuminate\Validation\ValidationException::withMessages(['to'=>__('marketing.period_limit')]);
        }
        $this->appliedFrom=$this->from;$this->appliedTo=$this->to;$this->appliedAccount=$this->account;
    }

    public function lastCompleteWeek(): void
    {
        $this->owner();$this->from=now('Asia/Tbilisi')->subDays(7)->toDateString();$this->to=now('Asia/Tbilisi')->subDay()->toDateString();$this->apply();
    }

    public function today(): void
    {
        $this->owner();$this->from=$this->to=now('Asia/Tbilisi')->toDateString();$this->apply();
    }

    public function resetProductFilters(): void
    {
        $this->owner();
        $this->reset('search', 'productFilter', 'productSort');
    }

    public function render()
    {
        $this->owner();
        $report=null;
        if(Schema::hasTable('marketing_attributions') && $this->appliedFrom) {
            $report=app(MarketingReport::class)->report($this->appliedFrom,$this->appliedTo,$this->appliedAccount);
        }
        $limitRows=[];
        $liveStale=false;
        $productMatches=0;
        if($report) {
            $now=CarbonImmutable::now('Asia/Tbilisi');
            $observed=$report['meta']['observed_at'] ?? null;
            $liveStale=$this->appliedTo===$now->toDateString() && (
                !$observed || CarbonImmutable::parse($observed, config('app.timezone'))->lt($now->subMinutes(75))
            );
            $needle=mb_strtolower(trim($this->search));
            $limitRows=array_values(array_filter($report['products'],function($p) use($needle) {
                if ($needle!=='' && !str_contains(mb_strtolower(implode(' ',[$p['id'],$p['catalog']['sku']??'',
                    $p['catalog']['product_name']??'',$p['catalog']['category_name']??''])), $needle)) return false;
                $m=$p['meta']??null;
                $clicks=($m['link_clicks_missing']??true)?null:($m['link_clicks']??null);
                return match($this->productFilter) {
                    'no_clicks'=>$clicks===0 && ($m['impressions']??0)>0,
                    'low_exposure'=>($p['catalog']['status']??null)==='active' && ($p['catalog']['stock']??0)>0
                        && ($m['impressions']??0)>0 && $m['impressions']<100,
                    'clicked_no_linked_sale'=>$clicks!==null && $clicks>0 && $p['ad_paid_orders']===0,
                    'paid'=>$p['paid_orders']>0,
                    'unknown'=>$clicks===null,
                    default=>true,
                };
            }));
            usort($limitRows,function($a,$b) {
                $score=function($p) {
                    $m=$p['meta']??null;
                    $clicks=($m['link_clicks_missing']??true)?null:($m['link_clicks']??null);
                    return match($this->productSort) {
                        'spend'=>$m['spend']??null,
                        'impressions'=>$m['impressions']??null,
                        'paid'=>$p['paid_orders'],
                        default=>$clicks,
                    };
                };
                return ($score($b)??-1)<=>($score($a)??-1) ?: $a['id']<=>$b['id'];
            });
            $productMatches=count($limitRows);
            $limitRows=array_slice($limitRows,0,100);
        }
        return view('livewire.admin.marketing.index',['report'=>$report,'productRows'=>$limitRows,'productMatches'=>$productMatches,'liveStale'=>$liveStale,'accounts'=>config('marketing.accounts',[])])
            ->layout('layouts.admin',['title'=>__('marketing.title')]);
    }
}
