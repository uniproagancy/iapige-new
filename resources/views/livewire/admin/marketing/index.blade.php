<div>
    <div class="card mb-2">
        <div class="card-body">
            <form wire:submit.prevent="apply" class="row gy-1 align-items-end">
                <div class="col-md-3"><label for="marketing-from">{{ __('marketing.from') }}</label><input id="marketing-from" type="date" wire:model="from" class="form-control">@error('from') <span class="text-danger">{{ $message }}</span> @enderror</div>
                <div class="col-md-3"><label for="marketing-to">{{ __('marketing.to') }}</label><input id="marketing-to" type="date" wire:model="to" class="form-control">@error('to') <span class="text-danger">{{ $message }}</span> @enderror</div>
                <div class="col-md-3"><label for="marketing-account">{{ __('marketing.account') }}</label><select id="marketing-account" wire:model="account" class="form-select">@foreach($accounts as $a)<option value="{{ $a }}">{{ __($a===config('marketing.secondary_account')?'marketing.account_secondary':'marketing.account_primary') }} · {{ substr($a,-4) }}</option>@endforeach</select></div>
                <div class="col-md-3"><button class="btn btn-primary me-1" type="submit">{{ __('marketing.apply') }}</button><button type="button" wire:click="today" class="btn btn-outline-secondary">{{ __('marketing.today') }}</button></div>
            </form>
            <button type="button" wire:click="lastCompleteWeek" class="btn btn-outline-secondary btn-sm mt-1">{{ __('marketing.week') }}</button>
            <span wire:loading class="text-info ms-1">…</span>
        </div>
    </div>
    @if(!$report)
        <div class="alert alert-warning p-2">{{ __('marketing.unavailable') }}</div>
    @else
        @php
            $m=$report['meta'];$c=$report['crm'];
            $fmt=static fn($v,$dec=0)=>$v===null?'—':number_format((float)$v,$dec,'.',',');
            $cash=static fn($v)=>$v===null?'—':number_format($v/100,2,'.',',').' GEL';
            $sp=static fn($v)=>$v===null?'—':number_format((float)$v,2,'.',',').' '.($m['currency']??'');
        @endphp
        @if($liveStale)<div class="alert alert-danger p-2" role="alert">{{ __('marketing.live_stale_warning') }}</div>@endif
        <div class="alert alert-info p-1">{{ __('marketing.meta_notice') }} {{ __('marketing.first_touch') }}</div>
        @if($this->account===config('marketing.secondary_account'))
            <div class="small text-muted">{{ __('marketing.secondary_scope') }} @if($m['brand_coverage']!==null) {{ $m['brand_coverage']['included'] }} / {{ $m['brand_coverage']['included']+$m['brand_coverage']['excluded'] }} @endif</div>
        @endif
        <div class="small text-muted mb-1">{{ __('marketing.stale') }}: {{ $m['observed_at']??'—' }} · {{ __('marketing.coverage') }}: {{ $m['covered_days'] }}/{{ $m['days'] }} · {{ __('marketing.meta_source') }}: {{ implode(', ',$m['sources'])?:'—' }} · {{ $m['account_timezone']??'—' }} @if($m['partial']||$m['covered_days']<$m['days']) <span class="badge bg-warning">{{ __('marketing.partial') }}</span>@endif</div>
        <div class="row g-1">
            @foreach([
                [__('marketing.meta_spend'),$m['available']?$sp($m['total']['spend']):'—',$m['gel']!==null?$fmt($m['gel'],2).' GEL':null],
                [__('marketing.meta_leads'),$m['available']?$fmt($m['total']['lead']):'—',null],
                [__('marketing.meta_purchases'),$m['available']?$fmt($m['total']['purchase']):'—',null],
                [__('marketing.meta_impressions'),$m['available']?$fmt($m['total']['impressions']):'—',null],
                [__('marketing.meta_landing'),$m['available']?$fmt($m['total']['landing']):'—',null],
                [__('marketing.views'),$fmt($report['siteViews']),null],
                [__('marketing.crm_paid'),$fmt($c['paid']),null],
                [__('marketing.crm_revenue'),$cash($c['revenue_cents']),null],
                [__('marketing.crm_attributed'),$fmt($c['attributed']).' / '.$fmt($c['paid']),$cash($c['attributed_revenue_cents'])],
                [__('marketing.unknown'),$fmt($c['unknown']),null],
            ] as [$label,$value,$sub])
            <div class="col-md-3 col-6"><div class="card h-100 mb-0"><div class="card-body p-1"><small class="text-muted">{{ $label }}</small><h3 class="mb-0">{{ $value }}</h3>@if($sub)<small>{{ $sub }}</small>@endif</div></div></div>
            @endforeach
        </div>
        <p class="small text-muted mt-1">{{ __('marketing.actual_paid_note') }} {{ __('marketing.attribution_first') }}: {{ $report['attributionFirst']??'—' }}</p>
        <div class="card my-2">
            <div class="card-header"><h4 class="card-title">{{ __('marketing.cohort') }}</h4></div>
            <div class="card-body"><div class="row">
                @foreach(['leads'=>'lead_count','cohort_paid'=>'cohort_paid','cohort_cancelled'=>'cancelled','cohort_unanswered'=>'unanswered','cohort_closed'=>'closed','cohort_open'=>'open','cohort_unknown'=>'cohort_unknown'] as $key=>$label)
                    <div class="col-md-2 col-4"><small>{{ __('marketing.'.$label) }}</small><h5>{{ $fmt($c[$key]) }}</h5></div>
                @endforeach
            </div><p class="small text-muted mb-0">{{ __($report['cohortMature']?'marketing.mature':'marketing.immature') }}</p></div>
        </div>
        <div class="card mb-2">
            <div class="card-header"><h4 class="card-title">{{ __('marketing.campaigns') }}</h4><small>{{ __('marketing.campaign_crm_note') }}</small></div>
            <div class="table-responsive"><table class="table table-sm">
                <thead><tr>@foreach(['campaign','spend','impressions','link_clicks','ctr','landing','meta_lead','cpl','meta_purchase','cpa','actual_sales','actual_revenue'] as $k)<th>{{ __('marketing.'.$k) }}</th>@endforeach</tr></thead>
                <tbody>
                    @foreach($m['campaigns'] as $id=>$row)
                    @php($actual=$report['campaignCrm'][$id]??null)
                    <tr><td>{{ $row['name']??$id }}<br><small>{{ $id }}</small></td><td>{{ $sp($row['spend']) }}</td><td>{{ $fmt($row['impressions']) }}</td><td>{{ $fmt($row['link_clicks_missing']?null:$row['link_clicks']) }}</td><td>{{ !$row['link_clicks_missing']&&$row['link_clicks']!==null&&$row['impressions']>0?$fmt(100*$row['link_clicks']/$row['impressions'],2).' %':'—' }}</td><td>{{ $fmt($row['landing']) }}</td><td>{{ $fmt($row['lead']) }}</td><td>{{ $row['lead']>0?$sp($row['spend']/$row['lead']):'—' }}</td><td>{{ $fmt($row['purchase']) }}</td><td>{{ $row['purchase']>0?$sp($row['spend']/$row['purchase']):'—' }}</td><td>{{ $fmt($actual['paid']??($c['unknown']>0 ? null : 0)) }}</td><td>{{ $cash($actual['revenue_cents']??($c['unknown']>0 ? null : 0)) }}</td></tr>
                    @endforeach
                </tbody>
            </table></div>
            @if(!$m['available'])<div class="p-1 text-muted">{{ __('marketing.missing') }}</div>@endif
        </div>
        <div class="card mb-2">
            <div class="card-header"><h4 class="card-title">{{ __('marketing.active_ads') }}</h4></div>
            <div class="table-responsive"><table class="table table-sm"><thead><tr>@foreach(['ad','adset','campaign','set','goal','learning','spend','meta_lead','meta_purchase','actual_sales','last_checked'] as $k)<th>{{ __('marketing.'.$k) }}</th>@endforeach</tr></thead><tbody>
                @foreach($m['active'] as $record)
                @php($detail=json_decode($record->metadata??'[]',true))
                @php($metrics=$m['ads'][$record->ad_id]??null)
                @php($actual=$report['adCrm'][$record->ad_id]??null)
                <tr><td>{{ $record->name??'—' }}<br><small>{{ $record->ad_id }}</small></td><td>{{ $record->adset_id }}</td><td>{{ $record->campaign_name??$record->campaign_id }}</td><td>{{ $detail['product_set_name']??'—' }} @if(isset($detail['product_set_count']))({{ $detail['product_set_count'] }}) @if(isset($detail['observed_at']))<br><small>{{ $detail['observed_at'] }}</small>@endif @endif</td><td>{{ $detail['goal']??'—' }}</td><td>{{ $detail['learning_status']??'—' }}</td><td>{{ $sp($metrics['spend']??null) }}</td><td>{{ $fmt($metrics['lead']??null) }}</td><td>{{ $fmt($metrics['purchase']??null) }}</td><td>{{ $fmt($actual['paid']??($c['unknown']>0 ? null : 0)) }}</td><td>{{ $record->observed_at }}</td></tr>
                @endforeach
            </tbody></table></div>
        </div>
        <div class="card mb-2"><div class="card-header"><h4 class="card-title">{{ __('marketing.bank_review') }}</h4></div><div class="card-body">
            <p>{{ __('marketing.bank_notice') }}</p>
            @if(!$report['bank']['available']) <p class="text-muted">{{ __('marketing.missing') }}</p> @endif
            <div class="row">
                @foreach(['confirmed','pending','rejected','not_applicable','unknown'] as $status)
                    <div class="col-md-2 col-4"><small>{{ __('marketing.'.$status) }}</small><h5>{{ $report['bank']['available']||$status==='unknown'?$report['bank'][$status]:'—' }}</h5></div>
                @endforeach
            </div>
        </div></div>
        <div class="card mb-2"><div class="card-header"><h4 class="card-title">{{ __('marketing.finance') }}</h4></div><div class="card-body">
            <p>{{ __('marketing.finance_notice') }}</p>
            @if(!$report['cost']['available'])<p class="text-warning">{{ __('marketing.finance_unavailable') }}</p>@endif
            <div class="row g-1">
            @foreach([
             [__('marketing.acquisition_coverage'),$c['known_acquisition_orders'].' / '.$c['paid']],
             [__('marketing.acquisition'),$c['known_acquisition_orders']?$cash($c['known_acquisition_cents']):'—'],
             [__('marketing.gross_subset'),$c['known_acquisition_orders']?$cash($c['covered_sales_cents']-$c['known_acquisition_cents']):'—'],
             [__('marketing.direct_cost_coverage'),$c['complete_direct_cost_orders'].' / '.$c['paid']],
             [__('marketing.direct_margin'),$c['complete_direct_cost_orders']?$cash($c['covered_direct_margin_cents']):'—'],
             [__('marketing.final_margin'),'—']
            ] as [$label,$value])<div class="col-md-4"><small>{{ $label }}</small><h5>{{ $value }}</h5></div>@endforeach
            </div>
        </div></div>
        <div class="card mb-2"><div class="card-header"><h4 class="card-title">{{ __('marketing.products') }}</h4><input wire:model.live.debounce.500ms="search" maxlength="120" class="form-control" placeholder="{{ __('marketing.search') }}" style="max-width:260px"></div><div class="card-body"><p>{{ __('marketing.products_notice') }}</p>
        <div class="row g-1 mb-2">
            <div class="col-sm-5"><label for="marketing-product-filter">{{ __('marketing.product_filter') }}</label><select id="marketing-product-filter" wire:model.live="productFilter" class="form-select">@foreach(['all','no_clicks','low_exposure','clicked_no_linked_sale','paid','unknown'] as $f)<option value="{{ $f }}">{{ __('marketing.filter_'.$f) }}</option>@endforeach</select></div>
            <div class="col-sm-4"><label for="marketing-product-sort">{{ __('marketing.product_sort') }}</label><select id="marketing-product-sort" wire:model.live="productSort" class="form-select">@foreach(['clicks','impressions','spend','paid'] as $f)<option value="{{ $f }}">{{ __('marketing.sort_'.$f) }}</option>@endforeach</select></div>
            <div class="col-sm-3 align-self-end"><button type="button" wire:click="resetProductFilters" class="btn btn-outline-secondary">{{ __('marketing.clear_filters') }}</button></div>
        </div>
        <p class="small">{{ __('marketing.clicks_notice') }}</p><p class="small">{{ __('marketing.no_views') }} {{ __('marketing.view_first') }}: {{ $report['viewFirst']??'—' }}</p>
        <p class="small">{{ __('marketing.product_scope') }}: {{ implode(', ',$m['product_scopes'])?:'—' }} · {{ __('marketing.product_spend_gap') }}: {{ $m['products_available']?$sp(array_sum(array_column($m['products'],'spend'))):'—' }}</p>
        <div class="table-responsive"><table class="table table-sm" style="min-width:1450px"><thead><tr>
        @foreach(['product','category','stock','views','ad_views','spend','impressions','link_clicks','ctr','landing','meta_lead','meta_purchase','lead_count','cohort_paid','cancelled','unanswered','closed','open','paid_count','ad_paid','revenue','cost_rows','gross_margin'] as $k)<th>{{ __('marketing.'.$k) }}</th>@endforeach
        </tr></thead><tbody>
        @forelse($productRows as $p)
        @php($productClicks=($p['meta']['link_clicks_missing']??true)?null:($p['meta']['link_clicks']??null))
        <tr><td>{{ $p['catalog']['product_name']??'#'.$p['id'] }}<br><small>#{{ $p['id'] }} · {{ $p['catalog']['sku']??'—' }}</small></td><td>{{ $p['catalog']['category_name']??'—' }}</td><td>{{ $fmt($p['catalog']['stock']??null) }}</td><td>{{ $fmt($p['views']) }}</td><td>{{ $fmt($p['ad_views']) }}</td><td>{{ $sp($p['meta']['spend']??null) }}</td><td>{{ $fmt($p['meta']['impressions']??null) }}</td><td>{{ $fmt($productClicks) }}</td><td>{{ $productClicks!==null&&($p['meta']['impressions']??0)>0?$fmt(100*$productClicks/$p['meta']['impressions'],2).' %':'—' }}</td><td>{{ $fmt($p['meta']['landing']??null) }}</td><td>{{ $fmt($p['meta']['lead']??null) }}</td><td>{{ $fmt($p['meta']['purchase']??null) }}</td><td>{{ $p['lead'] }}</td><td>{{ $p['cohort_paid'] }}/{{ $p['lead'] }} @if($p['lead']>0) ({{ $fmt($p['cohort_paid']*100/$p['lead'],1) }}%) @endif</td><td>{{ $p['cancelled'] }}</td><td>{{ $p['unanswered'] }}</td><td>{{ $p['closed'] }}</td><td>{{ $p['open'] }}</td><td>{{ $p['paid_orders'] }}</td><td>{{ $p['ad_paid_orders'] }}</td><td>{{ $cash($p['revenue_cents']) }}</td><td>{{ isset($p['cost'])?$p['cost']['known_lines'].' / '.$p['cost']['lines']:'—' }}</td><td>{{ $cash($p['gross_cents']) }}</td></tr>
        @empty <tr><td colspan="25">
            {{ __('marketing.no_product_results') }}
            @if(in_array($this->productFilter,['no_clicks','low_exposure','clicked_no_linked_sale'],true) && !$m['products_available'])
                {{ __('marketing.no_product_meta') }}
            @elseif($this->productFilter==='no_clicks')
                {{ __('marketing.no_explicit_zero') }}
            @endif
        </td></tr> @endforelse
        </tbody></table></div><small>{{ __('marketing.filter_counts', ['shown'=>count($productRows),'matched'=>$productMatches,'total'=>count($report['products'])]) }}</small>
        </div></div>
        <div class="card mb-2"><div class="card-header"><h4 class="card-title">{{ __('marketing.low_exposure') }}</h4></div><div class="card-body"><p>{{ __('marketing.low_notice') }}</p><div class="table-responsive"><table class="table table-sm"><thead><tr>@foreach(['product','stock','impressions','spend','views','lead_count','ad_paid'] as $k)<th>{{ __('marketing.'.$k) }}</th>@endforeach</tr></thead><tbody>
        @foreach(array_slice($report['lowExposure'],0,25) as $p)<tr><td>{{ $p['catalog']['product_name']??'#'.$p['id'] }} (#{{ $p['id'] }})</td><td>{{ $p['catalog']['stock'] }}</td><td>{{ $fmt($p['meta']['impressions']) }}</td><td>{{ $sp($p['meta']['spend']) }}</td><td>{{ $fmt($p['views']) }}</td><td>{{ $p['lead'] }}</td><td>{{ $p['ad_paid_orders'] }}</td></tr>@endforeach
        </tbody></table></div><small>{{ __('marketing.product_review_note') }}</small></div></div>
        <div class="alert alert-secondary p-1">{{ __('marketing.no_auto') }}</div>
    @endif
</div>
