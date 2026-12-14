<?php

namespace App\Services\Marketing;

use App\Services\Facebook\MetaCurrency;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/** Reporting only: fixed Graph API host, GET endpoints, explicit allowlist, no mutations. */
final class MetaReadClient
{
    public function configured(): bool
    {
        return $this->token() !== null;
    }

    private function token(): ?string
    {
        $path=config('marketing.token_file');
        // The dedicated file must live outside the application's document tree,
        // be regular and private, and may not be replaced by a symlink.
        if (!is_string($path) || !str_starts_with($path,'/') || is_link($path) || !is_file($path) || !is_readable($path)) return null;
        $real=realpath($path);$base=realpath(base_path());
        if(!$real || !$base || $real===$base || str_starts_with($real,$base.DIRECTORY_SEPARATOR) || (fileperms($real)&0077)!==0 || filesize($real)>8192) return null;
        $token=trim((string)file_get_contents($real));
        return preg_match('/^[A-Za-z0-9._-]{20,4096}$/D',$token)?$token:null;
    }

    private function request(string $path,array $query,bool $adMetadata=false): array
    {
        $version=config('marketing.api_version');
        if (!is_string($version) || !preg_match('/^v[0-9]{1,2}\.0$/D',$version) || ($adMetadata ? !Attribution::id($path) : !preg_match('~^act_[1-9][0-9]{5,31}(?:/(?:ads|insights))?$~D',$path))) {
            throw new RuntimeException('Invalid read endpoint');
        }
        $token=$this->token();
        if (!is_string($token) || $token==='') throw new RuntimeException('Read-only marketing credentials not configured');
        $response=Http::withToken($token)->connectTimeout(5)->timeout(30)->acceptJson()
            ->withoutRedirecting()->get('https://graph.facebook.com/'.$version.'/'.$path,$query);
        if (!$response->successful() || !is_array($response->json()) || isset($response->json()['error'])) {
            throw new RuntimeException('Meta marketing read failed');
        }
        return $response->json();
    }

    private function pages(string $path,array $params): array
    {
        $rows=[];$seen=[];
        for($p=0;$p<(int)config('marketing.max_pages',200);$p++) {
            $page=$this->request($path,$params+['limit'=>100]);
            if(!is_array($page['data']??null)) throw new RuntimeException('Malformed Meta page');
            array_push($rows,...$page['data']);
            if(empty($page['paging']['next'])) return $rows;
            // Never request a returned URL (it can contain tokens); reconstruct the fixed endpoint.
            $after=$page['paging']['cursors']['after']??null;
            if(!is_string($after) || $after==='' || strlen($after)>4096 || isset($seen[$after])) throw new RuntimeException('Missing/looped Meta pagination cursor');
            $seen[$after]=true;$params['after']=$after;
        }
        throw new RuntimeException('Meta paging limit reached; last good snapshot preserved');
    }

    public function refresh(string $account): int
    {
        if (!in_array($account,config('marketing.accounts',[]),true) || !Attribution::id($account)) throw new RuntimeException('Account not allowlisted');
        $path='act_'.$account;
        $info=$this->request($path,['fields'=>'account_id,currency,timezone_name']);
        if (($info['account_id']??null)!==$account || !is_string($info['currency']??null) || !is_string($info['timezone_name']??null)) throw new RuntimeException('Account metadata missing');
        $now=CarbonImmutable::now($info['timezone_name']);
        $active=$this->pages($path.'/ads',['fields'=>'id,name,adset_id,campaign_id,effective_status','effective_status'=>json_encode(['ACTIVE'], JSON_THROW_ON_ERROR)]);
        // The active list is filtered explicitly; never expose a paused row as active.
        $active=array_values(array_filter($active,fn($r)=>($r['effective_status']??null)==='ACTIVE'));
        $periods=[];$rates=[];
        for($i=0;$i<min(7,max(1,(int)config('marketing.lookback_days',7)));$i++) {
            $day=$now->subDays($i)->toDateString();
            $params=['level'=>'ad','fields'=>'campaign_id,campaign_name,adset_id,adset_name,ad_id,ad_name,spend,impressions,reach,frequency,inline_link_clicks,outbound_clicks,actions','time_range'=>json_encode(['since'=>$day,'until'=>$day],JSON_THROW_ON_ERROR)];
            $ads=$this->pages($path.'/insights',$params);
            $period=['since'=>$day,'until'=>$day,'partial'=>$i===0,'ads'=>$ads];
            // Product breakdown failure is explicit, not a fabricated zero.
            try {
                $period['products']=$this->pages($path.'/insights',array_replace($params,['breakdowns'=>'product_id','fields'=>'campaign_id,adset_id,ad_id,spend,impressions,inline_link_clicks,actions']));
                // Validate all product rows now. A malformed breakdown must not discard good ad data.
                foreach($period['products'] as $row) app(MetaSnapshots::class)->row($row,true);
                $period['product_scope']='all requested ads; breakdown may be incomplete';
            } catch(\Throwable $e) {
                unset($period['products']);
                Log::warning('Marketing product breakdown unavailable',['exception_type'=>get_class($e)]);
            }
            $periods[]=$period;
            if ($info['currency']==='USD' && in_array($info['timezone_name'],['Asia/Tbilisi','Asia/Baku'],true)) {
                $fx=app(MetaCurrency::class);$fx->warm($day);$rates[$day]=$fx->cachedRate($day);
            } elseif ($info['currency']==='GEL') {
                $rates[$day]=1;
            }
        }
        $proofs=[];
        if ($account===config('marketing.secondary_account')) {
            $ids=[];
            foreach ($active as $row) $ids[]=$row['id']??null;
            foreach ($periods as $period) {
                foreach (array_merge($period['ads'],$period['products']??[]) as $row) $ids[]=$row['ad_id']??null;
            }
            $ids=array_values(array_unique(array_filter($ids,fn($id)=>Attribution::id($id))));
            if (count($ids)>(int)config('marketing.secondary_metadata_limit')) throw new RuntimeException('Secondary Meta metadata limit exceeded; last good snapshot preserved');
            foreach ($ids as $id) {
                // A transport/permission failure is not a real zero: do not replace last good data.
                $proof=$this->request($id,['fields'=>'id,account_id,campaign_id,adset_id,creative{object_story_spec,effective_object_story_id,object_story_id},adset{id,promoted_object}'],true);
                if (($proof['id']??null)!==$id || ($proof['account_id']??null)!==$account) throw new RuntimeException('Secondary Meta ad metadata invalid; last good snapshot preserved');
                $proofs[]=$proof;
            }
        }
        return app(MetaSnapshots::class)->store(['account_id'=>$account,'currency'=>$info['currency'],'account_timezone'=>$info['timezone_name'],
            'captured_at'=>now()->toIso8601String(),'active_ads'=>$active,'periods'=>$periods,'brand_proofs'=>$proofs],'marketing-api',$rates);
    }
}
