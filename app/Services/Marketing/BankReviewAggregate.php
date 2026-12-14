<?php

namespace App\Services\Marketing;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Log;

final class BankReviewAggregate
{
    public function __construct(private BankReviewRowsProvider $provider) {}
    public function forPaidOrders(array $ids): array
    {
        $result=['available'=>false,'confirmed'=>0,'pending'=>0,'rejected'=>0,'not_applicable'=>0,'unknown'=>count($ids)];
        if(!$ids || !Schema::hasTable('order_deliveries')||!Schema::hasTable('order_delivery_bank_reviews')) return $result;
        $delivery=DB::table('order_deliveries')->whereIn('order_id',$ids)->get(['order_id','delivery_date']);
        if($delivery->isEmpty())return $result;
        try {
            $lookup=array_fill_keys($ids,true);$statuses=[];
            foreach($this->provider->read((string)$delivery->min('delivery_date'),(string)$delivery->max('delivery_date')) as $row) {
                $id=$row['order_id']??null;$status=$row['status']??null;
                if (!isset($lookup[$id]) || !in_array($status,['confirmed','pending','rejected','not_applicable'],true))continue;
                // Effective status only; conflicting rows are unknown, not double counted.
                if(isset($statuses[$id]) && $statuses[$id]!==$status)$statuses[$id]='unknown';
                else $statuses[$id]=$status;
            }
            $result['available']=true;
            foreach($statuses as $s)if($s!=='unknown'){$result[$s]++;$result['unknown']--;}
        }catch(\Throwable $e){Log::warning('IAPI bank review aggregate unavailable',['error_type'=>get_class($e)]);}
        return $result;
    }
}
