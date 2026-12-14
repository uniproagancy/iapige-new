<?php

namespace App\Services\Marketing;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class CostCoverage
{
    public function __construct(private FinanceInputsProvider $finance) {}

    private function cents(mixed $value): ?int
    {
        return is_numeric($value) && is_finite((float)$value) && (float)$value>=0 ? (int)round((float)$value*100) : null;
    }

    /** Historical costs match exact delivery/item ID and quantity. No inferred current supplier cost. */
    public function forPaidOrders(array $ids): array
    {
        $empty=['available'=>false,'by_product'=>[],'by_order'=>[],'manual_daily_boost_known_cents'=>null];
        if (!$ids || !Schema::hasTable('order_deliveries') || !Schema::hasTable('order_delivery_items')) return $empty;
        $deliveryRows=DB::table('order_deliveries')->whereIn('order_id',$ids)->where('status','!=','cancelled')
            ->get(['id','order_id','delivery_date'])->keyBy('order_id');
        if ($deliveryRows->isEmpty()) return $empty;
        $from=(string)$deliveryRows->min('delivery_date');$to=(string)$deliveryRows->max('delivery_date');
        $input=$this->finance->read($from,$to);
        if (!($input['available']??false)) return $empty;
        $result=$empty;$result['available']=true;
        $snapshots=DB::table('order_delivery_items')->whereIn('order_delivery_id',$deliveryRows->pluck('id'))
            ->where('is_active',true)->get(['id','order_item_id','order_delivery_id','product_id','qty'])->whereNotNull('order_item_id')->keyBy('order_item_id');
        $lines=DB::table('order_items')->whereIn('order_id',$ids)->get(['id','order_id','product_id','qty','sum']);
        foreach ($lines as $line) {
            $d=$deliveryRows->get($line->order_id);$snapshot=$snapshots->get($line->id);
            $cost=null;
            if ($d && $snapshot && (int)$snapshot->order_delivery_id===(int)$d->id && (int)$snapshot->qty===(int)$line->qty
                && (int)$snapshot->product_id===(int)$line->product_id) {
                $id=$snapshot->id;
                $raw=$this->cents($input['items'][$id]??null);
                if ($raw!==null && array_key_exists($id,$input['item_cost_is_unit']??[])) {
                    $cost=($input['item_cost_is_unit'][$id]===true)?(int)round((float)$input['items'][$id]*100*(int)$line->qty):$raw;
                }
            }
            $pid=(int)$line->product_id;$oid=(int)$line->order_id;$sale=$this->cents($line->sum)??0;
            $result['by_product'][$pid]??=['lines'=>0,'known_lines'=>0,'sales_cents'=>0,'known_sales_cents'=>0,'known_cost_cents'=>0];
            $result['by_order'][$oid]??=['lines'=>0,'known_lines'=>0,'known_cost_cents'=>0,'courier_cents'=>null,'other_cents'=>null];
            $p=&$result['by_product'][$pid];$o=&$result['by_order'][$oid];
            ++$p['lines'];++$o['lines'];$p['sales_cents']+=$sale;
            if ($cost!==null) {
                ++$p['known_lines'];++$o['known_lines'];$p['known_sales_cents']+=$sale;$p['known_cost_cents']+=$cost;$o['known_cost_cents']+=$cost;
            }
            unset($p,$o);
        }
        foreach($result['by_order'] as $oid=>&$order) {
            if ($d=$deliveryRows->get($oid)) {
                $expenses=$input['deliveries'][$d->id]??[];
                $order['courier_cents']=$this->cents($expenses['courier']??null);
                $order['other_cents']=$this->cents($expenses['other']??null);
            }
        }
        unset($order);
        // Manually entered boost remains separate; never add it to Meta spend automatically.
        $boost=0;$hasBoost=false;
        foreach(($input['days']??[]) as $day) if (($v=$this->cents($day['boost']??null))!==null) {$boost+=$v;$hasBoost=true;}
        $result['manual_daily_boost_known_cents']=$hasBoost?$boost:null;
        return $result;
    }
}
