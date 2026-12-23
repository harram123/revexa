<?php

namespace App\Seeders;

use App\Services\ThreadIndex;
use DateTimeImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Run explicitly; never register in a production/default DatabaseSeeder. */
final class CrmChatLoadSeeder extends Seeder
{
    public function run(): void
    {
        if (!app()->environment('local','testing')) {
            throw new RuntimeException('CRM load seeder is blocked outside local/testing, including --force.');
        }
        $connection=DB::connection();
        $driver=$connection->getDriverName();
        if (!in_array($driver,['mysql','sqlite'],true)) {
            throw new RuntimeException('CRM load seeder supports MySQL/MariaDB or SQLite only.');
        }
        if ($driver==='mysql' && !in_array($connection->getConfig('host'),['127.0.0.1','localhost','::1'],true)) {
            throw new RuntimeException('CRM load seeder is restricted to a loopback MySQL/MariaDB server.');
        }
        foreach (['users','messages','crm_thread_index','crm_calls'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('Run php artisan migrate before seeding; missing '.$table);
        }
        $accounts=CrmChatLoadData::accounts();
        $batchSize=$driver==='sqlite'?100:500;
        // Atomic fixture insertion: errors roll back all newly created users/messages/index rows.
        [$usersCreated,$messagesCreated,$alreadyPresent,$threads]=DB::transaction(function () use($accounts,$batchSize) {
            $emails=array_column($accounts,'email');
            $existing=DB::table('users')->whereIn('email',$emails)->orderBy('id')->lockForUpdate()->get()->keyBy('email');
            $ids=[];$created=0;$now=now()->format('Y-m-d H:i:s');
            $nowDate=new DateTimeImmutable($now);
            $start=$nowDate->setTimestamp($nowDate->getTimestamp()-30*86400)->format('Y-m-d H:i:s');
            if ($admin=$existing->get($accounts[0]['email'])) $start=(string)$admin->created_at;
            foreach ($accounts as $account) {
                $row=$existing->get($account['email']);
                if ($row) {
                    // Never claim or reset a real account that happens to have a reserved address.
                    if ($row->name!==$account['name'] || $row->department!==CrmChatLoadData::DEPARTMENT || $row->role!==$account['role'] || $row->status!=='active') {
                        throw new RuntimeException('Demo account collision or changed role/status: '.$account['email'].'. No existing account was modified.');
                    }
                    $ids[]=(int)$row->id;
                } else {
                    $ids[]=(int)DB::table('users')->insertGetId($account+[
                        'password'=>Hash::make(CrmChatLoadData::PASSWORD), 'status'=>'active',
                        'department'=>CrmChatLoadData::DEPARTMENT, 'designation'=>'Demo '.$account['role'],
                        'created_at'=>$start,'updated_at'=>$now,
                    ]);
                    $created++;
                }
            }
            // Keep the timeline stable on reruns. The first demo admin is the anchor.
            $startDate=new DateTimeImmutable((string)DB::table('users')->where('id',$ids[0])->value('created_at'));
            $anchor=$startDate->setTimestamp($startDate->getTimestamp()+30*86400);
            $batch=[];$inserted=0;$present=0;$latest=[];
            $save=function(array $rows) use($ids,&$inserted,&$present,&$latest): void {
                if (!$rows) return;
                $uuids=array_column($rows,'client_id');
                $existingRows=DB::table('messages')->whereIn('sender_id',$ids)->whereIn('client_id',$uuids)
                    ->get(['id','sender_id','recipient_id','client_id'])->keyBy('client_id');
                $new=[];
                foreach ($rows as $row) {
                    $old=$existingRows->get($row['client_id']);
                    if ($old) {
                        if ((int)$old->sender_id!==$row['sender_id'] || (int)$old->recipient_id!==$row['recipient_id']) {
                            throw new RuntimeException('Demo message identifier collision. No existing message was modified.');
                        }
                        $present++;
                    } else $new[]=$row;
                }
                if ($new) {
                    // Normal INSERT (not INSERT IGNORE): constraints/errors cannot be silently skipped.
                    DB::table('messages')->insert($new);
                    $inserted+=count($new);
                    $existingRows=DB::table('messages')->whereIn('sender_id',$ids)->whereIn('client_id',$uuids)
                        ->get(['id','sender_id','recipient_id','client_id'])->keyBy('client_id');
                }
                if ($existingRows->count()!==count($rows)) throw new RuntimeException('Fixture batch verification failed.');
                foreach ($existingRows as $m) {
                    $key=min($m->sender_id,$m->recipient_id).':'.max($m->sender_id,$m->recipient_id);
                    if (!isset($latest[$key]) || $m->id>$latest[$key]->id) $latest[$key]=$m;
                }
            };
            foreach (CrmChatLoadData::messages($ids,$anchor) as $row) {
                $batch[]=$row;
                if (count($batch)===$batchSize) { $save($batch);$batch=[]; }
            }
            $save($batch);
            if ($inserted+$present!==CrmChatLoadData::COUNT || count($latest)!==235) {
                throw new RuntimeException('Unexpected demo fixture totals.');
            }
            // Derived index is updated with max(existing,new), never overwriting a newer real message.
            ThreadIndex::upsert($latest);
            return [$created,$inserted,$present,count($latest)];
        },3);
        $this->command?->info("CRM demo users: 50 ({$usersCreated} new).");
        $this->command?->info("Demo messages: 50000 ({$messagesCreated} new, {$alreadyPresent} already present).");
        $this->command?->info("Allowed conversation pairs: {$threads}. Existing accounts and messages were not changed.");
        $this->command?->line('Test login: admin@crm-load.test / '.CrmChatLoadData::PASSWORD);
    }
}
