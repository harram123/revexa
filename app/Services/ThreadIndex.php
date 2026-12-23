<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

class ThreadIndex
{
    /** A derived, rebuildable index. Unread counts remain based on original messages. */
    public static function upsert(iterable $messages): void
    {
        $rows=[];
        foreach($messages as $m){
            foreach([[(int)$m->sender_id,(int)$m->recipient_id],[(int)$m->recipient_id,(int)$m->sender_id]] as [$owner,$peer]){
                $key=$owner.':'.$peer;$last=max((int)$m->id,$rows[$key]['last_message_id']??0);
                $rows[$key]=['owner_id'=>$owner,'peer_id'=>$peer,'last_message_id'=>$last];
            }
        }
        if(!$rows)return;
        // Stable lock ordering reduces deadlocks on simultaneous sends.
        uasort($rows,fn($a,$b)=>[$a['owner_id'],$a['peer_id']]<=>[$b['owner_id'],$b['peer_id']]);
        foreach(array_chunk(array_values($rows),200) as $batch){
            $driver=DB::getDriverName();
            if($driver==='mysql')$expression=DB::raw(DB::connection()->getConfig('use_upsert_alias')?'GREATEST(last_message_id, laravel_upsert_alias.last_message_id)':'GREATEST(last_message_id, VALUES(last_message_id))');
            elseif($driver==='sqlite')$expression=DB::raw('MAX(last_message_id, excluded.last_message_id)');
            else throw new \RuntimeException('CRM conversation indexing supports MySQL/MariaDB and SQLite.');
            DB::table('crm_thread_index')->upsert($batch,['owner_id','peer_id'],['last_message_id'=>$expression]);
        }
    }
}
