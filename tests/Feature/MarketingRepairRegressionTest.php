<?php

namespace Tests\Feature;

use App\Http\Middleware\TrackPageView;
use App\Jobs\SendPixelEventJob;
use App\Models\CallbackRequest;
use App\Models\Order;
use App\Models\OrderPixelData;
use App\Models\PaymentTransaction;
use App\Models\Product;
use App\Services\Facebook\MetaCurrency;
use App\Services\Facebook\Pixel;
use App\Services\Feeds\ProductFeed;
use App\Services\Payments\Drivers\CredoInstallment;
use App\Services\Payments\PaymentManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use XMLWriter;

class MarketingRepairRegressionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Http::preventStrayRequests();
        config(['services.facebook.fx_cache_store' => 'array']);
        Schema::create('orders', function (Blueprint $t): void {
            $t->id();
            $t->string('number');
            $t->string('status');
            $t->boolean('is_paid')->default(false);
            $t->timestamp('paid_at')->nullable();
            $t->decimal('total', 12, 2);
            $t->string('name')->nullable();
            $t->string('phone')->nullable();
            $t->string('email')->nullable();
            $t->string('city')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('order_items', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('order_id');
            $t->unsignedBigInteger('product_id');
            $t->decimal('price', 12, 2);
            $t->integer('qty');
            $t->timestamps();
        });
        Schema::create('order_pixel_data', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('order_id')->unique();
            $t->string('event_id');
            foreach (['fbp', 'fbc', 'ip', 'user_agent', 'source_url', 'external_id', 'action_source'] as $field) {
                $t->string($field)->nullable();
            }
            $t->boolean('consented');
            foreach (['sent_at', 'occurred_at', 'browser_sent_at'] as $field) {
                $t->timestamp($field)->nullable();
            }
            $t->json('custom_data')->nullable();
            $t->json('user_data')->nullable();
            $t->timestamps();
        });
        Schema::create('payment_transactions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('order_id');
            $t->string('driver');
            $t->string('external_id');
            $t->string('status');
            $t->json('response')->nullable();
            $t->timestamp('checked_at')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->timestamps();
        });
    }

    private function order(bool $paid = false, string $status = Order::COMPLETED): Order
    {
        $id = DB::table('orders')->insertGetId([
            'number' => 'TEST-'.uniqid(), 'status' => $status, 'is_paid' => $paid,
            'paid_at' => $paid ? now()->subMinutes(10) : null,
            'name' => 'Fixture Customer', 'email' => 'fixture@example.invalid',
            'total' => 499, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('order_items')->insert(['order_id' => $id, 'product_id' => 32584, 'qty' => 1, 'price' => 499]);

        return Order::with('items')->findOrFail($id);
    }

    public function test_credo_status_is_information_only(): void
    {
        $order = $this->order();
        $tx = PaymentTransaction::create(['order_id' => $order->id, 'driver' => 'credo-installment',
            'external_id' => 'fixture', 'status' => 'pending']);
        config(['credo.merchant_id' => 'fixture', 'credo.secret' => 'fixture', 'credo.status_url' => 'https://bank.example.invalid/status']);
        Http::fake(['https://bank.example.invalid/status*' => Http::response(['status' => 200, 'data' => 5])]);
        $driver = app(CredoInstallment::class);
        self::assertFalse($driver->confirm($tx));
        self::assertSame(5, $tx->fresh()->response['status']['data']);
        self::assertSame('pending', $tx->fresh()->status);
        app(PaymentManager::class)->settle($tx, true);
        self::assertFalse($order->fresh()->is_paid);
        self::assertNull($tx->fresh()->paid_at);
        self::assertSame('pending', $tx->fresh()->status);
        self::assertTrue(PaymentManager::informationalOnly('credo-split'));
        self::assertFalse(PaymentManager::informationalOnly('bog-card'));
        self::assertFalse(PaymentManager::informationalOnly('tbc-installment'));
        Http::assertSentCount(1);
    }

    public function test_website_purchase_is_paid_only_and_reuses_original_identity_once(): void
    {
        config(['services.facebook.pixel_id' => 'fixture', 'services.facebook.access_token' => 'fixture',
            'services.facebook.api_version' => 'v26.0']);
        Http::fake(['https://graph.facebook.com/*' => Http::response(['events_received' => 1])]);
        $pixel = new Pixel;
        $order = $this->order();
        $snapshot = OrderPixelData::create(['order_id' => $order->id, 'event_id' => 'fixture-original-id',
            'action_source' => 'website', 'consented' => true, 'ip' => '192.0.2.10',
            'user_agent' => 'fixture browser', 'fbp' => 'fb.1.1700000000000.12345',
            'fbc' => 'fb.1.1700000000000.fixture', 'external_id' => 'fixture-visitor',
            'source_url' => 'https://shop.example.invalid/product/32584']);
        self::assertFalse($pixel->reportPurchase($order));
        Http::assertNothingSent();
        $paidAt = now()->subMinutes(5);
        DB::table('orders')->where('id', $order->id)->update(['is_paid' => true, 'paid_at' => $paidAt]);
        self::assertTrue($pixel->reportPurchase($order->fresh()));
        self::assertFalse($pixel->reportPurchase($order->fresh()));
        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($paidAt) {
            $e = $request->data()['data'][0];
            return $e['event_name'] === 'Purchase' && $e['event_id'] === 'fixture-original-id'
                && $e['event_time'] === $paidAt->getTimestamp() && $e['action_source'] === 'website'
                && $e['custom_data']['currency'] === 'GEL' && (float) $e['custom_data']['value'] === 499.0
                && $e['custom_data']['content_ids'] === ['32584']
                && $e['user_data']['client_ip_address'] === '192.0.2.10'
                && $e['user_data']['client_user_agent'] === 'fixture browser'
                && $e['user_data']['fbp'] === 'fb.1.1700000000000.12345'
                && $e['user_data']['fbc'] === 'fb.1.1700000000000.fixture';
        });
        self::assertNotNull($snapshot->fresh()->sent_at);
    }

    public function test_staff_source_is_valid_and_existing_website_snapshot_not_replaced(): void
    {
        $pixel = new Pixel;
        $order = $this->order(true);
        $snapshot = $pixel->snapshotForStaffOrder($order, 'phone_call');
        self::assertSame('phone_call', $snapshot->action_source);
        self::assertSame($snapshot->event_id, $pixel->snapshotForStaffOrder($order)->event_id);
        self::assertSame('phone_call', $snapshot->fresh()->action_source);
        self::assertSame('other', $pixel->snapshotForStaffOrder($this->order(true), 'phone')->action_source);
    }

    public function test_browser_server_pair_uses_exact_product_and_values(): void
    {
        config(['services.facebook.pixel_id' => 'fixture', 'services.facebook.access_token' => 'fixture',
            'services.facebook.api_version' => 'v26.0', 'services.facebook.queue_events' => false]);
        Http::fake(['https://graph.facebook.com/*' => Http::response(['events_received' => 1])]);
        $pixel = new Pixel;
        $card = ['id' => 32584, 'name' => 'Fixture CWF704', 'brand' => 'Chigo', 'price' => 499.25];
        $pairs = [
            $pixel->viewContent($card),
            $pixel->addToCart($card + ['qty' => 2]),
            $pixel->initiateCheckout([$card + ['qty' => 2]], 998.50),
            $pixel->addToWishlist($card),
            $pixel->search('fixture'),
            $pixel->lead(),
        ];
        $expected = ['ViewContent', 'AddToCart', 'InitiateCheckout', 'AddToWishlist', 'Search', 'Lead'];
        self::assertSame($expected, array_column($pairs, 'event'));
        Http::assertSentCount(count($pairs));
        foreach ($pairs as $i => $pair) {
            self::assertNotEmpty($pair['id']);
            $e = Http::recorded()[$i][0]->data()['data'][0];
            self::assertSame($pair['id'], $e['event_id']);
            self::assertSame($pair['event'], $e['event_name']);
            if ($i < 4) {
                self::assertSame('GEL', $e['custom_data']['currency']);
                self::assertSame(['32584'], $e['custom_data']['content_ids']);
                self::assertSame($pair['data'], $e['custom_data']);
            }
        }
        self::assertSame(499.25, (float) $pairs[0]['data']['value']);
        self::assertSame(998.50, (float) $pairs[1]['data']['value']);
        self::assertSame(998.50, (float) $pairs[2]['data']['value']);
        self::assertCount(6, array_unique(array_column($pairs, 'id')));
    }

    public function test_shared_network_does_not_merge_pageview_event_ids(): void
    {
        config(['services.facebook.pixel_id' => 'fixture', 'services.facebook.access_token' => 'fixture',
            'services.facebook.api_version' => 'v26.0', 'services.facebook.queue_events' => false]);
        Http::fake(['https://graph.facebook.com/*' => Http::response(['events_received' => 1])]);
        $middleware = new TrackPageView(new Pixel);
        $ids = [];
        for ($i = 0; $i < 2; $i++) {
            $request = Request::create('https://shop.example.invalid/product/fixture', 'GET', [],
                [], [], ['REMOTE_ADDR' => '192.0.2.1', 'HTTP_USER_AGENT' => 'Mozilla/5.0 fixture']);
            app()->instance('request', $request);
            $middleware->handle($request, fn () => new Response('fixture'));
            $id = view()->shared('fbEventId');
            $ids[] = $id;
            self::assertSame($id, Http::recorded()[$i][0]->data()['data'][0]['event_id']);
        }
        self::assertNotSame($ids[0], $ids[1]);
        Http::assertSentCount(2);
    }

    private function retryPayload(string $event = 'PageView', ?int $occurred = null): array
    {
        return ['event_name' => $event, 'event_id' => 'retry-fixture', 'event_time' => $occurred ?? time(),
            'action_source' => 'website', 'event_source_url' => 'https://shop.example.invalid/product/fixture',
            'user_data' => ['client_user_agent' => 'fixture browser', 'client_ip_address' => '192.0.2.1']];
    }

    public function test_retry_worker_never_sends_legacy_or_expired_events(): void
    {
        config(['services.facebook.pixel_id' => 'fixture', 'services.facebook.access_token' => 'fixture',
            'services.facebook.api_version' => 'v26.0']);
        Http::fake(['https://graph.facebook.com/*' => Http::response(['events_received' => 1])]);
        $pixel = new Pixel;
        $legacy = (new SendPixelEventJob('PageView', $this->retryPayload()))->onQueue('meta')->withFakeQueueInteractions();
        $legacy->handle($pixel);
        $legacy->assertReleased(86400);
        $expired = (new SendPixelEventJob('PageView', $this->retryPayload(occurred: time() - 172801)))->withFakeQueueInteractions();
        $expired->handle($pixel);
        $expired->assertFailed();
        Http::assertNothingSent();

        $payload = $this->retryPayload();
        $valid = (new SendPixelEventJob('PageView', $payload))->withFakeQueueInteractions();
        self::assertSame('meta-retry-v2', $valid->queue);
        $valid->handle($pixel);
        $valid->assertNotFailed();
        Http::assertSent(fn ($r) => $r->data()['data'][0] === $payload);
        Http::assertSentCount(1);
    }

    public function test_future_direct_failure_dispatches_new_queue_only(): void
    {
        config(['services.facebook.pixel_id' => 'fixture', 'services.facebook.access_token' => 'fixture',
            'services.facebook.api_version' => 'v26.0', 'services.facebook.queue_events' => false]);
        Http::fake(['https://graph.facebook.com/*' => Http::response(['error' => 'fixture'], 503)]);
        Queue::fake();
        $pixel = new Pixel;
        $p = $this->retryPayload();
        $pixel->dispatchEvent('PageView', $p);
        Queue::assertPushed(SendPixelEventJob::class, fn ($job) => $job->queue === 'meta-retry-v2' && $job->payload === $p);
        Http::assertSentCount(1);
    }

    public function test_future_purchase_retry_requires_paid_snapshot_and_never_duplicates(): void
    {
        config(['services.facebook.pixel_id' => 'fixture', 'services.facebook.access_token' => 'fixture',
            'services.facebook.api_version' => 'v26.0']);
        Http::fake(['https://graph.facebook.com/*' => Http::response(['events_received' => 1])]);
        $pixel = new Pixel;
        $order = $this->order(true);
        $data = ['currency' => 'GEL', 'value' => 499, 'content_ids' => ['32584']];
        $snapshot = OrderPixelData::create(['order_id' => $order->id, 'event_id' => 'retry-fixture',
            'action_source' => 'website', 'consented' => true, 'occurred_at' => $order->paid_at,
            'custom_data' => $data, 'user_data' => ['client_user_agent' => 'fixture browser']]);
        $payload = $this->retryPayload('Purchase', $order->paid_at->getTimestamp()) + ['custom_data' => $data];
        $valid = (new SendPixelEventJob('Purchase', $payload, $snapshot->id))->withFakeQueueInteractions();
        $valid->handle($pixel);
        self::assertNotNull($snapshot->fresh()->sent_at);
        $valid->handle($pixel);
        Http::assertSentCount(1);
        $unpaid = $this->order(false);
        $bad = OrderPixelData::create(['order_id' => $unpaid->id, 'event_id' => 'retry-fixture',
            'action_source' => 'website', 'consented' => true, 'occurred_at' => now(), 'custom_data' => $data]);
        $invalid = (new SendPixelEventJob('Purchase', $payload, $bad->id))->withFakeQueueInteractions();
        $invalid->handle($pixel);
        $invalid->assertFailed();
        Http::assertSentCount(1);
    }

    public function test_meta_only_currency_conversion_uses_official_event_date_quote(): void
    {
        config(['services.facebook.pixel_id' => 'fixture', 'services.facebook.access_token' => 'fixture',
            'services.facebook.api_version' => 'v26.0', 'services.facebook.queue_events' => false]);
        $fx = new MetaCurrency;
        $date = $fx->eventDate(time());
        Http::fake([
            'https://nbg.gov.ge/*' => Http::response([['date' => $date.'T00:00:00.000Z', 'currencies' => [
                ['code' => 'USD', 'quantity' => 1, 'rate' => 2.588, 'validFromDate' => $date.'T00:00:00.000Z'],
            ]]]),
            'https://graph.facebook.com/*' => Http::response(['events_received' => 1]),
        ]);
        self::assertTrue($fx->warm($date));
        $original = ['currency' => 'GEL', 'value' => 499, 'contents' => [['id' => '32584','item_price' => 499]]];
        $converted = $fx->convert($original, time());
        self::assertSame('USD', $converted['currency']);
        self::assertSame(192.81, $converted['value']);
        self::assertSame(192.81, $converted['contents'][0]['item_price']);
        self::assertSame('GEL', $original['currency']);
        self::assertSame($converted, $fx->convert($converted, time())); // Never convert twice.
        $pixel = new Pixel;
        $pair = $pixel->viewContent(['id' => 32584, 'price' => 499, 'name' => 'Fixture']);
        self::assertSame('USD', $pair['data']['currency']);
        Http::assertSent(fn ($r) => $r->url() !== MetaCurrency::NBG_URL && isset($r->data()['data'][0]) && $r->data()['data'][0]['custom_data'] === $pair['data']);
        $order = $this->order(true);
        $snapshot = $pixel->snapshotForStaffOrder($order, 'phone_call');
        self::assertTrue($pixel->reportPurchase($order));
        self::assertSame('USD', $snapshot->fresh()->custom_data['currency']);
        self::assertSame(192.81, (float) $snapshot->fresh()->custom_data['value']);
        self::assertSame(499.0, (float) $order->fresh()->total);
    }

    public function test_warm_command_caches_today_and_published_tomorrow_quote(): void
    {
        $fx = new MetaCurrency;
        $today = $fx->eventDate(time());
        $tomorrow = $fx->eventDate(time() + 86400);
        Http::fake(['https://nbg.gov.ge/*' => function ($request) use ($today, $tomorrow) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            $date = $query['date'] ?? null;
            self::assertContains($date, [$today, $tomorrow]);
            return Http::response([['date' => $date.'T00:00:00.000Z', 'currencies' => [
                ['code' => 'USD', 'quantity' => 1, 'rate' => 2.588, 'validFromDate' => $date.'T00:00:00.000Z'],
            ]]]);
        }]);
        $this->artisan('meta:fx-warm')->assertSuccessful();
        self::assertSame('USD', $fx->convert(['currency' => 'GEL', 'value' => 499], time())['currency']);
        self::assertSame('USD', $fx->convert(['currency' => 'GEL', 'value' => 499], time() + 86400)['currency']);
        $this->artisan('meta:fx-warm')->assertSuccessful();
        Http::assertSentCount(2);
    }

    public function test_missing_rate_retains_true_gel_without_network_on_event_path(): void
    {
        $fx = new MetaCurrency;
        Http::fake();
        $data = ['currency'=>'GEL','value'=>499];
        self::assertSame($data, $fx->convert($data, time()));
        Http::assertNothingSent();
    }

    public function test_feed_complete_then_failure_preserves_last_good_file(): void
    {
        Storage::fake('local');
        config(['feeds.fixture' => ['locale' => 'en', 'path' => 'feeds/fixture.xml',
            'title' => 'fixture', 'description' => 'fixture']]);
        $feed = new class extends ProductFeed {
            public array $ids = [1, 2, 3];
            protected function key(): string { return 'fixture'; }
            protected function query() {
                return new class($this->ids) {
                    public function __construct(private array $ids) {}
                    public function chunkById(int $size, callable $callback): void {
                        $callback(array_map(function ($id) {
                            $p = new Product; $p->forceFill(['id' => $id]); return $p;
                        }, $this->ids));
                    }
                };
            }
            protected function writeItem(XMLWriter $xml, Product $product): void {
                if ($product->id === 99) { throw new \RuntimeException('fixture write failure'); }
                $xml->startElement('item'); $xml->writeElement('g:id', (string) $product->id);
                $xml->endElement(); $this->written++;
            }
        };
        $path = $feed->generate();
        $lastGood = file_get_contents($path);
        self::assertStringContainsString('<g:id>3</g:id>', $lastGood);
        self::assertSame('en', config('app.locale') === 'en' ? 'en' : app()->getLocale());
        foreach ([[1, 99], [1, 1], []] as $bad) {
            $feed->ids = $bad;
            try {
                $feed->generate();
                self::fail('Invalid catalog candidate must not publish');
            } catch (\RuntimeException $e) {
                self::assertSame($lastGood, file_get_contents($path));
            }
        }
        $feed->ids = [4, 5];
        self::assertStringContainsString('<g:id>5</g:id>', file_get_contents($feed->generate()));
    }

    public function test_real_quick_order_to_operator_paid_purchase(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            foreach (['delivery','address','comment','payment','payment_status','payment_bank'] as $f) $t->string($f)->nullable();
            $t->decimal('subtotal',12,2)->default(0); $t->decimal('shipping',12,2)->default(0);
        });
        Schema::table('order_items', function (Blueprint $t) {
            $t->string('sku')->nullable(); $t->string('name')->nullable(); $t->decimal('sum',12,2)->default(0);
        });
        Schema::create('products', function (Blueprint $t) {
            $t->id(); $t->string('sku'); $t->decimal('price',12,2);
            $t->integer('stock'); $t->string('status'); $t->integer('sales_count')->default(0);
            $t->boolean('is_preorder')->default(false); $t->unsignedBigInteger('brand_id')->nullable();
            $t->timestamp('published_at')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('product_translations', function (Blueprint $t) {
            $t->id(); $t->integer('product_id'); $t->string('locale'); $t->string('name');
        });
        Schema::create('promotions', function (Blueprint $t) {
            $t->id(); $t->boolean('is_active'); $t->timestamp('starts_at')->nullable(); $t->timestamp('ends_at')->nullable(); $t->integer('sort_order')->default(0);
        });
        Schema::create('promotion_product', function (Blueprint $t) {
            $t->id(); $t->integer('promotion_id'); $t->integer('product_id');
            foreach (['promo_price','discount_percent','stock_limit','sold','sort_order'] as $f) $t->integer($f)->nullable();
        });
        Schema::create('payment_methods', function (Blueprint $t) {
            $t->id(); $t->string('code'); $t->string('driver')->nullable(); $t->boolean('is_active');
            $t->boolean('is_online'); $t->integer('sort_order')->default(0); $t->decimal('min_total',12,2)->nullable(); $t->decimal('max_total',12,2)->nullable();
        });
        Schema::create('callback_requests', function (Blueprint $t) {
            $t->id(); $t->string('submission_key')->unique();
            foreach (['submission_owner','request_hash','name','phone','comment','status','page','source_url','product_name','product_sku','currency','payment_category','payment_method','lead_event_id','external_id','fbp','fbc','ip','user_agent','checkout_event_id'] as $f) $t->string($f)->nullable();
            foreach (['user_id','product_id','quantity','handled_by','order_id'] as $f) $t->integer($f)->nullable();
            foreach (['unit_price','total'] as $f) $t->decimal($f,12,2)->nullable();
            $t->boolean('consented'); $t->timestamp('handled_at')->nullable(); $t->timestamp('checkout_started_at')->nullable(); $t->json('checkout_data')->nullable(); $t->timestamps();
        });
        Schema::create('order_events', function (Blueprint $t) {
            $t->id(); $t->integer('order_id'); $t->integer('user_id')->nullable();
            foreach (['type','from','to','note'] as $f) $t->string($f)->nullable();
            $t->timestamps();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('email')->nullable();
        });
        DB::table('users')->insert(['id'=>99,'name'=>'Fixture operator']);
        DB::table('products')->insert(['id'=>32584,'sku'=>'FIXTURE-32584','price'=>499,'stock'=>10,'status'=>Product::STATUS_ACTIVE]);
        DB::table('product_translations')->insert(['product_id'=>32584,'locale'=>app()->getLocale(),'name'=>'Fixture product']);
        DB::table('payment_methods')->insert(['code'=>'transfer','is_active'=>true,'is_online'=>false]);
        config(['services.facebook.pixel_id'=>'fixture','services.facebook.access_token'=>'fixture','services.facebook.api_version'=>'v26.0','services.facebook.queue_events'=>false]);
        $fx = app(MetaCurrency::class); $date = $fx->eventDate(time());
        Http::fake([
            'https://nbg.gov.ge/*'=>Http::response([['date'=>$date.'T00:00:00.000Z','currencies'=>[['code'=>'USD','quantity'=>1,'rate'=>2.588,'validFromDate'=>$date.'T00:00:00.000Z']]]]),
            'https://graph.facebook.com/*'=>Http::response(['events_received'=>1]),
        ]);
        self::assertTrue($fx->warm($date));
        $quick=app(\App\Services\Orders\QuickOrder::class);
        $input=['name'=>'Fixture Customer','phone'=>'+995555000000','productId'=>32584,'quantity'=>1,'paymentCategory'=>'transfer','paymentMethod'=>'transfer','submissionKey'=>(string) \Illuminate\Support\Str::uuid()];
        $context=['owner'=>str_repeat('a',64),'visitor'=>'fixture-visitor','source_url'=>'https://shop.example.invalid/product/32584','fbp'=>'fb.1.1700000000000.12345','fbc'=>'fb.1.1700000000000.fixture','client_ip_address'=>'192.0.2.10','client_user_agent'=>'fixture customer browser','consented'=>true];
        $lead=$quick->capture($input,$context);
        self::assertSame($lead->id,$quick->capture($input,$context)->id);
        $pixel=app(Pixel::class);
        $leadPair=$pixel->savedLead($lead);
        $order=$quick->orderForLead($lead->id,99);
        self::assertSame($order->id,$quick->orderForLead($lead->id,99)->id);
        $lead=$lead->fresh(); $checkoutPair=$pixel->quickCheckout($lead,$order);
        $snapshot=OrderPixelData::where('order_id',$order->id)->firstOrFail();
        self::assertFalse($order->is_paid); self::assertFalse($pixel->reportPurchase($order));
        self::assertSame(499.0,(float)$order->total); self::assertSame(499.0,(float)$lead->total);
        self::assertSame($lead->id,CallbackRequest::where('order_id',$order->id)->firstOrFail()->id);
        $staff=\App\Models\User::findOrFail(99);
        $this->actingAs($staff);
        \Illuminate\Support\Facades\Gate::define('admin',fn ($user)=>$user->id===99);
        $show=new \App\Livewire\Admin\Orders\Show;
        $show->order=$order; $show->paymentBank='Fixture bank';
        $show->markPaid();
        $order=$order->fresh();
        self::assertTrue($order->is_paid); self::assertNotNull($order->paid_at);
        self::assertNotNull($snapshot->fresh()->sent_at);
        $show->markPaid();
        self::assertFalse($pixel->reportPurchase($order));
        $events=collect(Http::recorded())->filter(fn ($r)=>str_contains($r[0]->url(),'graph.facebook.com'))->map(fn ($r)=>$r[0]->data()['data'][0])->values()->all();
        self::assertSame(['Lead','InitiateCheckout','Purchase'],array_column($events,'event_name'));
        self::assertSame([$leadPair['id'],$checkoutPair['id'],$snapshot->event_id],array_column($events,'event_id'));
        self::assertCount(3,array_unique(array_column($events,'event_id')));
        foreach ($events as $event) {
            self::assertSame('USD',$event['custom_data']['currency']);
            self::assertSame(192.81,(float)$event['custom_data']['value']);
            self::assertSame(['32584'],$event['custom_data']['content_ids']);
            self::assertSame($context['fbp'],$event['user_data']['fbp']);
            self::assertSame($context['fbc'],$event['user_data']['fbc']);
            self::assertSame($context['client_ip_address'],$event['user_data']['client_ip_address']);
            self::assertSame($context['client_user_agent'],$event['user_data']['client_user_agent']);
            self::assertSame($context['source_url'],$event['event_source_url']);
            self::assertSame('website',$event['action_source']);
            self::assertSame(hash('sha256',$context['visitor']),$event['user_data']['external_id']);
            self::assertSame(hash('sha256','995555000000'),$event['user_data']['ph']);
            self::assertSame(192.81,(float)$event['custom_data']['contents'][0]['item_price']);
            self::assertSame(1,$event['custom_data']['contents'][0]['quantity']);
        }
        self::assertSame($leadPair['data'],$events[0]['custom_data']);
        self::assertSame($checkoutPair['data'],$events[1]['custom_data']);
        self::assertSame($order->number,$events[1]['custom_data']['order_id']);
        self::assertSame($order->number,$events[2]['custom_data']['order_id']);
        self::assertSame($order->paid_at->getTimestamp(),$events[2]['event_time']);
        self::assertSame(1,Order::count()); self::assertSame(1,CallbackRequest::count());
        self::assertSame(499.0,(float)$order->total);
    }
}
