<?php
namespace Tests\Feature;
use App\Livewire\Admin\MarketingAnalytics;
use App\Models\User;
use App\Services\Marketing\{Attribution,BankReviewRowsProvider,FinanceInputsProvider,MarketingReport,MetaSnapshots};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Http,Schema};
use Livewire\Livewire;
class MarketingAnalyticsTest extends TestCase
{
    private const ACCOUNT='604783428196041';
    private const CAMPAIGN='120252209810080287';
    private const SET='120252209810090287';
    private const AD='120252209810100287';

    protected function setUp():void
    {
        parent::setUp();
        $this->assertSame('sqlite',config('database.default'));
        $this->assertSame(':memory:',config('database.connections.sqlite.database'));
        Http::preventStrayRequests();
        config(['sales-chat.managed'=>false,'sales-chat.enabled'=>false,'app.key'=>'base64:'.base64_encode(str_repeat('x',32)),'marketing.enabled'=>true,'marketing.accounts'=>[self::ACCOUNT],'marketing.refresh_enabled'=>false,'services.facebook.fx_cache_store'=>'array']);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-11 20:45:00','Asia/Tbilisi'));
        (require database_path('migrations/2026_12_11_203000_create_marketing_analytics_tables.php'))->up();
        Schema::create('orders',function(Blueprint $t){$t->id();$t->string('number');$t->string('status');$t->boolean('is_paid');$t->timestamp('paid_at')->nullable();$t->decimal('total',12,2);$t->decimal('subtotal',12,2);$t->timestamps();$t->softDeletes();});
        Schema::create('callback_requests',function(Blueprint $t){$t->id();$t->unsignedBigInteger('order_id')->nullable();$t->unsignedBigInteger('product_id')->nullable();$t->string('status');$t->timestamps();});
        Schema::create('order_items',function(Blueprint $t){$t->id();$t->unsignedBigInteger('order_id');$t->unsignedBigInteger('product_id')->nullable();$t->integer('qty');$t->decimal('sum',12,2);});
        Schema::create('order_deliveries',function(Blueprint $t){$t->id();$t->unsignedBigInteger('order_id');$t->date('delivery_date');$t->string('status');});
        Schema::create('order_delivery_items',function(Blueprint $t){$t->id();$t->unsignedBigInteger('order_delivery_id');$t->unsignedBigInteger('order_item_id');$t->unsignedBigInteger('product_id');$t->integer('qty');$t->boolean('is_active');});
        Schema::create('order_delivery_bank_reviews',function(Blueprint $t){$t->id();});
        Schema::create('products',function(Blueprint $t){$t->id();$t->string('sku');$t->integer('stock');$t->decimal('price',12,2);$t->unsignedBigInteger('category_id')->nullable();$t->string('status');$t->softDeletes();});
        $this->app->instance(FinanceInputsProvider::class,new class extends FinanceInputsProvider{
            public function read(string $from,string $to):array{return ['available'=>true,'items'=>[101=>90,102=>45],'item_cost_is_unit'=>[101=>true,102=>false],'deliveries'=>[11=>['courier'=>10,'other'=>0]],'days'=>['2026-12-11'=>['boost'=>20]]];}
        });
        $this->app->instance(BankReviewRowsProvider::class,new class extends BankReviewRowsProvider{
            public function read(string $from,string $to):array{return [['order_id'=>1,'status'=>'confirmed','customer_name'=>'DO NOT EXPOSE'],['order_id'=>1,'status'=>'confirmed'],['order_id'=>2,'status'=>'pending'],['order_id'=>4,'status'=>'confirmed']];}
        });
    }
    protected function tearDown():void{$this->travelBack();parent::tearDown();}
    private function fixture():array
    {
        return ['account_id'=>self::ACCOUNT,'currency'=>'USD','account_timezone'=>'Asia/Baku','captured_at'=>now()->toIso8601String(),'active_ads'=>[['id'=>self::AD,'campaign_id'=>self::CAMPAIGN,'adset_id'=>self::SET,'status'=>'ACTIVE','name'=>'Test aggregate ad']],
            'periods'=>[['since'=>'2026-12-11','until'=>'2026-12-11','partial'=>true,'ads'=>[['ad_id'=>self::AD,'adset_id'=>self::SET,'campaign_id'=>self::CAMPAIGN,'campaign_name'=>'Test aggregate campaign','spend'=>'20.50','impressions'=>1000,'actions'=>['offsite_conversion.fb_pixel_lead'=>4,'offsite_conversion.fb_pixel_purchase'=>1,'landing_page_view'=>200]]],
                'products'=>[['ad_id'=>self::AD,'campaign_id'=>self::CAMPAIGN,'product_id'=>'16522, pine','spend'=>'10.25','impressions'=>40,'actions'=>['offsite_conversion.fb_pixel_lead'=>2]]],'product_scope'=>'verified subset']]];
    }
    private function touch(?string $consent='all',array $params=[],?User $user=null,string $agent='Mozilla/5.0'):Request
    {
        $r=Request::create('/product/test','GET',$params,$consent===null?[]:['cookie_consent'=>$consent],[],['HTTP_USER_AGENT'=>$agent]);
        $r->setLaravelSession(app('session')->driver());$r->setUserResolver(fn()=>$user);return $r;
    }
    private function ids():array{return ['utm_source'=>'facebook','utm_medium'=>'cpc','utm_id'=>self::CAMPAIGN,'utm_term'=>self::SET,'utm_content'=>self::AD];}
    public function test_verified_utm_consent_idempotent_view_original_snapshot():void
    {
        app(MetaSnapshots::class)->store($this->fixture(),'connector-import');$s=app(Attribution::class);
        $bad=$this->touch('necessary',$this->ids());$s->observe($bad);$this->assertNull($s->current($bad));
        $valid=$this->touch('all',$this->ids());$s->observe($valid);$this->assertSame(self::AD,$s->current($valid)['last']['ad_id']);
        $s->snapshot('lead',1,$valid);$s->productView(16522,$valid);$s->productView(16522,$valid);
        $this->assertSame(1,(int)DB::table('marketing_daily_views')->sum('views'));
        $revisit=$this->touch('all');$s->observe($revisit);$s->productView(16522,$revisit);
        $this->assertSame(2,(int)DB::table('marketing_daily_views')->sum('views'));
        $unknown=$this->touch('all',array_replace($this->ids(),['utm_content'=>'999999999999999']));$s->observe($unknown);
        $this->assertSame(self::AD,$s->current($unknown)['last']['ad_id']);
        $s->copyLead(1,10);$this->assertSame(self::AD,DB::table('marketing_attributions')->where('subject_type','order')->where('subject_id',10)->value('ad_id'));
        $s->copyLead(1,10);$this->assertSame(2,DB::table('marketing_attributions')->count());
        $staff=new User;$staff->forceFill(['role'=>User::OPERATOR]);$s->observe($this->touch('all',$this->ids(),$staff));$this->assertNull($s->current($this->touch('all')));
        $s->observe($this->touch('all',$this->ids(),null,'facebookexternalhit/1.1'));$this->assertNull($s->current($this->touch('all')));
        $s->observe($valid);$this->travel(31)->days();$this->assertNull($s->current($valid));
    }
    private function order(int $i,string $number,string $status,bool $paid,?string $date,?string $deleted=null):void
    {
        DB::table('orders')->insert(['id'=>$i,'number'=>$number,'status'=>$status,'is_paid'=>$paid,'paid_at'=>$date,'total'=>300,'subtotal'=>290,'created_at'=>'2026-12-01 10:00:00','updated_at'=>now(),'deleted_at'=>$deleted]);
    }
    public function test_crm_paid_cohort_cost_bank_and_product_separation():void
    {
        app(MetaSnapshots::class)->store($this->fixture(),'connector-import');
        $a=app(Attribution::class);$r=$this->touch('all',$this->ids());$a->observe($r);$a->snapshot('lead',1,$r);$a->copyLead(1,1);
        $this->order(1,'REAL-1','completed',true,'2026-12-11 12:00:00');$this->order(2,'REAL-2','completed',true,'2026-12-11 14:00:00');
        $this->order(3,'IAPI-261211-03701','completed',true,'2026-12-11 14:00:00');$this->order(4,'CANCELLED','cancelled',true,'2026-12-11 14:00:00');$this->order(5,'DELETED','completed',true,'2026-12-11 14:00:00','2026-12-11 16:00:00');
        $this->order(6,'UNPAID','noanswer',false,null);$this->order(7,'FLAG-WITHOUT-DATE','completed',true,null);
        foreach([[1,1,'called'],[2,6,'called'],[3,4,'called'],[4,3,'called'],[5,null,'closed']] as [$id,$oid,$status]) DB::table('callback_requests')->insert(['id'=>$id,'order_id'=>$oid,'product_id'=>16522,'status'=>$status,'created_at'=>'2026-12-04 11:00:00','updated_at'=>now()]);
        DB::table('order_items')->insert([['id'=>1,'order_id'=>1,'product_id'=>16522,'qty'=>2,'sum'=>200],['id'=>2,'order_id'=>1,'product_id'=>16522,'qty'=>1,'sum'=>90],['id'=>3,'order_id'=>2,'product_id'=>16522,'qty'=>1,'sum'=>290]]);
        DB::table('order_deliveries')->insert([['id'=>11,'order_id'=>1,'delivery_date'=>'2026-12-11','status'=>'delivered'],['id'=>12,'order_id'=>2,'delivery_date'=>'2026-12-11','status'=>'delivered']]);
        DB::table('order_delivery_items')->insert([['id'=>101,'order_delivery_id'=>11,'order_item_id'=>1,'product_id'=>16522,'qty'=>2,'is_active'=>true],['id'=>102,'order_delivery_id'=>11,'order_item_id'=>2,'product_id'=>16522,'qty'=>1,'is_active'=>true],['id'=>103,'order_delivery_id'=>12,'order_item_id'=>3,'product_id'=>16522,'qty'=>1,'is_active'=>true]]);
        DB::table('products')->insert(['id'=>16522,'sku'=>'16522','stock'=>2,'price'=>100,'status'=>'active']);
        $s=app(MarketingReport::class)->report('2026-12-11','2026-12-11',self::ACCOUNT);
        $this->assertSame(2,$s['crm']['paid']);$this->assertSame(60000,$s['crm']['revenue_cents']);$this->assertSame(1,$s['crm']['attributed']);$this->assertSame(1,$s['crm']['unknown']);
        $this->assertSame(2,$s['products'][16522]['paid_orders']);$this->assertSame(1,$s['products'][16522]['ad_paid_orders']);
        $this->assertSame(22500,$s['crm']['known_acquisition_cents']);$this->assertSame(1,$s['crm']['known_acquisition_orders']);
        $this->assertSame(1,$s['crm']['complete_direct_cost_orders']);$this->assertSame(6500,$s['crm']['covered_direct_margin_cents']);
        $this->assertNull($s['products'][16522]['gross_cents']);$this->assertSame(2,$s['products'][16522]['cost']['known_lines']);
        $this->assertSame(2000,$s['cost']['manual_daily_boost_known_cents']);$this->assertNull($s['meta']['gel']);
        $this->assertSame(1,$s['bank']['confirmed']);$this->assertSame(1,$s['bank']['pending']);$this->assertSame(0,$s['bank']['unknown']);$this->assertStringNotContainsString('DO NOT EXPOSE',json_encode($s));
        $cohort=app(MarketingReport::class)->report('2026-12-04','2026-12-04',self::ACCOUNT);
        $this->assertSame(0,$cohort['crm']['paid']);$this->assertSame(4,$cohort['crm']['leads']);$this->assertSame(1,$cohort['crm']['cohort_paid']);
        $this->assertSame(1,$cohort['crm']['cohort_unanswered']);$this->assertSame(1,$cohort['crm']['cohort_cancelled']);$this->assertSame(1,$cohort['crm']['cohort_closed']);
    }
    public function test_snapshot_idempotence_duplicate_rejected():void
    {
        $s=app(MetaSnapshots::class);$f=$this->fixture();$this->assertSame(1,$s->store($f,'connector-import'));$this->assertSame(1,$s->store($f,'connector-import'));
        $this->assertSame(1,DB::table('marketing_meta_daily')->count());$this->assertSame(1,DB::table('marketing_ad_dimensions')->count());
        $f['periods'][0]['ads'][]=$f['periods'][0]['ads'][0];
        try{$s->store($f,'connector-import');$this->fail('Duplicate accepted');}catch(\InvalidArgumentException){}$this->assertSame(1,DB::table('marketing_meta_daily')->count());
    }
    public function test_actual_import_totals_and_interval_coverage():void
    {
        $path=base_path('../iapi-marketing-preview-20261211/meta_connector_import_ready.json');
        if(!is_file($path))$this->markTestSkipped('Actual aggregate snapshot fixture not supplied');
        $this->artisan('marketing:import-meta',['file'=>$path])->assertExitCode(0);$this->assertSame(2,DB::table('marketing_meta_daily')->count());
        $s=app(MarketingReport::class)->report('2026-12-11','2026-12-11',self::ACCOUNT);
        $this->assertEqualsWithDelta(220.03,$s['meta']['total']['spend'],.001);$this->assertCount(7,$s['meta']['active']);$this->assertTrue($s['meta']['partial']);
        $w=app(MarketingReport::class)->report('2026-12-04','2026-12-10',self::ACCOUNT);
        $this->assertEqualsWithDelta(2071.91,$w['meta']['total']['spend'],.01);$this->assertCount(152,$w['meta']['products']);$this->assertEqualsWithDelta(688.53,array_sum(array_column($w['meta']['products'],'spend')),.02);$this->assertEqualsWithDelta(48.62,$w['meta']['products'][16522]['spend'],.02);
        $this->assertSame(7,$w['meta']['covered_days']);$this->assertFalse($w['meta']['partial']);
    }
    public function test_product_click_filters_and_rates_separate_missing_from_explicit_zero():void
    {
        $f=$this->fixture();
        $f['periods'][0]['ads'][0]['inline_link_clicks']=200;
        $base=$f['periods'][0]['products'][0];
        $f['periods'][0]['products']=[
            array_replace($base,['product_id'=>'16522, multiple','inline_link_clicks'=>8,'impressions'=>40]),
            array_replace($base,['product_id'=>'16538, zero','inline_link_clicks'=>0,'impressions'=>50]),
            array_replace($base,['product_id'=>'16777, unavailable','impressions'=>60]),
        ];
        foreach([16522,16538,16777] as $id)
            DB::table('products')->insert(['id'=>$id,'sku'=>'SKU-TEST-'.$id,'stock'=>2,'price'=>100,'status'=>'active']);
        app(MetaSnapshots::class)->store($f,'connector-import');
        $r=app(MarketingReport::class)->report('2026-12-11','2026-12-11',self::ACCOUNT);
        $this->assertSame(200,$r['meta']['total']['link_clicks']);
        $this->assertSame(8,$r['products'][16522]['meta']['link_clicks']);
        $this->assertSame(0,$r['products'][16538]['meta']['link_clicks']);
        $this->assertFalse($r['products'][16538]['meta']['link_clicks_missing']);
        $this->assertNull($r['products'][16777]['meta']['link_clicks']);
        $this->assertTrue($r['products'][16777]['meta']['link_clicks_missing']);
        $u=new User;$u->forceFill(['id'=>1,'role'=>User::ADMIN,'name'=>'Owner Fixture']);$this->actingAs($u);
        Livewire::test(MarketingAnalytics::class)->assertSee('20.00 %')
            ->assertSeeInOrder(['SKU-TEST-16522','SKU-TEST-16538','SKU-TEST-16777'])
            ->set('productFilter','no_clicks')->assertSee('SKU-TEST-16538')->assertDontSee('SKU-TEST-16777')
            ->set('productFilter','unknown')->assertSee('SKU-TEST-16777')->assertDontSee('SKU-TEST-16538')
            ->set('productFilter','clicked_no_linked_sale')->assertSee('SKU-TEST-16522')->assertDontSee('SKU-TEST-16538');
        $yesterday=$f['periods'][0];$yesterday['since']=$yesterday['until']='2026-12-10';
        unset($yesterday['products'][0]['inline_link_clicks']);
        $f['periods'][]=$yesterday;
        app(MetaSnapshots::class)->store($f,'connector-import');
        $r=app(MarketingReport::class)->report('2026-12-10','2026-12-11',self::ACCOUNT);
        $this->assertSame(8,$r['products'][16522]['meta']['link_clicks']);
        $this->assertTrue($r['products'][16522]['meta']['link_clicks_missing']);
    }

    public function test_today_warns_after_stale_refresh_and_product_filters_can_be_cleared():void
    {
        app()->setLocale('en');
        $f=$this->fixture();
        $f['captured_at']=now()->subMinutes(76)->toIso8601String();
        app(MetaSnapshots::class)->store($f,'marketing-api');
        $user=new User;
        $user->forceFill(['id'=>1,'role'=>User::ADMIN,'name'=>'Owner']);
        $this->actingAs($user);
        Livewire::test(MarketingAnalytics::class)
            ->assertSee('Today’s Meta data has not refreshed')
            ->set('search','no-such-product')
            ->set('productFilter','no_clicks')
            ->assertSee('No rows match this filter.')
            ->call('resetProductFilters')
            ->assertSet('search','')
            ->assertSet('productFilter','all')
            ->assertSet('productSort','clicks')
            ->call('lastCompleteWeek')
            ->assertDontSee('Today’s Meta data has not refreshed');
        $f['captured_at']=now()->subMinutes(10)->toIso8601String();
        app(MetaSnapshots::class)->store($f,'marketing-api');
        Livewire::test(MarketingAnalytics::class)->assertDontSee('Today’s Meta data has not refreshed');
    }

    public function test_operator_forbidden_owner_component_renders():void
    {
        $operator=new User;$operator->forceFill(['id'=>2,'role'=>User::OPERATOR]);
        $this->actingAs($operator)->get('/admin/marketing-analytics')->assertForbidden();
        $owner=new User;$owner->forceFill(['id'=>1,'role'=>User::ADMIN,'name'=>'Owner Fixture']);$this->actingAs($owner);
        app(MetaSnapshots::class)->store($this->fixture(),'connector-import');
        Livewire::test(MarketingAnalytics::class)->assertSee('20.50 USD')->assertSee('Test aggregate campaign');
        Schema::create('supplier_category_map',fn(Blueprint $t)=>$t->unsignedBigInteger('category_id')->nullable());
        $this->withoutExceptionHandling()->withoutVite()->get('/admin/marketing-analytics')->assertOk()->assertSee('20.50 USD')->assertSee('Test aggregate campaign');
    }

    public function test_read_only_api_uses_private_file_and_keeps_last_snapshot_on_failure():void
    {
        // Generated fixture only. No real secret and no real network call.
        $path=tempnam(sys_get_temp_dir(),'iapi-meta-test-');
        chmod($path,0600);file_put_contents($path,str_repeat('x',32));
        try {
            config(['marketing.token_file'=>$path,'marketing.lookback_days'=>1,'marketing.max_pages'=>2]);
            $client=app(\App\Services\Marketing\MetaReadClient::class);
            $this->assertTrue($client->configured());
            chmod($path,0644);$this->assertFalse($client->configured());chmod($path,0600);
            $ads=$this->fixture()['periods'][0]['ads'];
            $products=$this->fixture()['periods'][0]['products'];
            Http::fake(function(\Illuminate\Http\Client\Request $r)use($ads,$products){
                if(str_starts_with($r->url(),'https://nbg.gov.ge/')) {
                    return Http::response([['date'=>'2026-12-11','currencies'=>[['code'=>'USD','quantity'=>1,'validFromDate'=>'2026-12-11','rate'=>2.588]]]],200);
                }
                $this->assertSame('GET',$r->method());$this->assertTrue($r->hasHeader('Authorization','Bearer '.str_repeat('x',32)));
                $this->assertStringStartsWith('https://graph.facebook.com/', $r->url());
                $p=parse_url($r->url(),PHP_URL_PATH);
                if(str_ends_with($p,'/ads'))return Http::response(['data'=>[['id'=>self::AD,'adset_id'=>self::SET,'campaign_id'=>self::CAMPAIGN,'effective_status'=>'ACTIVE']]],200);
                if(str_ends_with($p,'/insights'))return Http::response(['data'=>str_contains($r->url(),'breakdowns=product_id')?$products:$ads],200);
                return Http::response(['account_id'=>self::ACCOUNT,'currency'=>'USD','timezone_name'=>'Asia/Baku'],200);
            });
            $this->assertSame(1,$client->refresh(self::ACCOUNT));
            $report=app(MarketingReport::class)->report('2026-12-11','2026-12-11',self::ACCOUNT);
            $this->assertSame(53.05,$report['meta']['gel']); // $20.50 * official fixture 2.588
            $this->assertSame(20.5,$report['meta']['total']['spend']);
            Http::fake(['*'=>Http::response(['error'=>['message'=>'private fake response']],403)]);
            try{$client->refresh(self::ACCOUNT);$this->fail('Failed API refresh accepted');}catch(\RuntimeException){}
            $this->assertEquals(20.5,app(MarketingReport::class)->report('2026-12-11','2026-12-11',self::ACCOUNT)['meta']['total']['spend']);
        } finally { unlink($path); }
    }

    public function test_secondary_read_only_scope_filters_active_historical_and_products_without_erasing_last_good_cache():void
    {
        $account='924585735239858';$page='103447072710661';$pixel='1280014533998229';
        $ids=['120210000000000011','120210000000000012','120210000000000013','120210000000000014','120210000000000015','120210000000000016'];
        $path=tempnam(sys_get_temp_dir(),'iapi-meta-secondary-test-');chmod($path,0600);file_put_contents($path,str_repeat('y',32));
        try {
            config(['marketing.token_file'=>$path,'marketing.accounts'=>[self::ACCOUNT,$account],'marketing.lookback_days'=>1]);
            $active=[];$ads=[];$products=[];$proofs=[];
            foreach($ids as $i=>$id) {
                $active[]=['id'=>$id,'campaign_id'=>self::CAMPAIGN,'adset_id'=>self::SET,'effective_status'=>$i===1?'PAUSED':'ACTIVE'];
                $ads[]=['ad_id'=>$id,'campaign_id'=>self::CAMPAIGN,'adset_id'=>self::SET,'spend'=>(string)($i+1),'impressions'=>100];
                $products[]=['ad_id'=>$id,'campaign_id'=>self::CAMPAIGN,'product_id'=>'16522, pine','spend'=>(string)($i+1),'impressions'=>100];
                $proofs[$id]=['id'=>$id,'account_id'=>$account,'campaign_id'=>$i===5?'120200000000000005':self::CAMPAIGN,'adset_id'=>self::SET,
                    'creative'=>$i===3?[]:['effective_object_story_id'=>($i===2?'1202000000000':$page).'_1234567890123'],
                    'adset'=>['id'=>self::SET,'promoted_object'=>$i===0?['pixel_id'=>$pixel]:($i===4?['pixel_id'=>'1202000000000']:[])]];
            }
            $fail=false;
            Http::fake(function(\Illuminate\Http\Client\Request $r)use($account,$active,$ads,$products,$proofs,$ids,&$fail){
                $url=$r->url();$endpoint=basename(parse_url($url,PHP_URL_PATH));
                $this->assertSame('GET',$r->method());
                $this->assertStringStartsWith('https://graph.facebook.com/',$url);
                $this->assertTrue($r->hasHeader('Authorization','Bearer '.str_repeat('y',32)));
                $this->assertStringNotContainsString('access_token',$url);
                if ($endpoint==='ads') return Http::response(['data'=>$active]);
                if ($endpoint==='insights') return Http::response(['data'=>str_contains($url,'breakdowns=product_id')?$products:$ads]);
                if ($endpoint==='act_'.$account) return Http::response(['account_id'=>$account,'currency'=>'GEL','timezone_name'=>'Asia/Baku']);
                if ($fail && $endpoint===$ids[3]) return Http::response(['error'=>['message'=>'fixture']],403);
                return Http::response($proofs[$endpoint]??[],isset($proofs[$endpoint])?200:404);
            });
            $client=app(\App\Services\Marketing\MetaReadClient::class);
            $this->assertSame(1,$client->refresh($account));
            $report=app(MarketingReport::class)->report('2026-12-11','2026-12-11',$account)['meta'];
            $this->assertSame(3.0,$report['total']['spend']); // IAPI active plus its paused historical ad.
            $this->assertSame([$ids[0],$ids[1]],array_map('strval',array_keys($report['ads'])));
            $this->assertSame([$ids[0]],$report['active']->pluck('ad_id')->all());
            $this->assertSame(['included'=>2,'excluded'=>4],$report['brand_coverage']);
            $this->assertSame(3.0,$report['products'][16522]['spend']);
            $this->assertNull(DB::table('marketing_ad_dimensions')->whereIn('ad_id',array_slice($ids,2))->first());
            $fail=true;
            try{$client->refresh($account);$this->fail('Failed secondary proof lookup accepted');}catch(\RuntimeException){}
            $this->assertSame(3.0,app(MarketingReport::class)->report('2026-12-11','2026-12-11',$account)['meta']['total']['spend']);
            $this->assertSame(2,DB::table('marketing_ad_dimensions')->where('account_id',$account)->count());
            $unscoped=$this->fixture();$unscoped['account_id']=$account;
            try{app(MetaSnapshots::class)->store($unscoped,'connector-import');$this->fail('Unscoped secondary import accepted');}catch(\InvalidArgumentException){}
            $this->assertSame(1,DB::table('marketing_meta_daily')->where('account_id',$account)->count());
        } finally {unlink($path);}
    }
}
