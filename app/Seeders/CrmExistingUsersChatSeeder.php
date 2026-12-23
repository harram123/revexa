<?php

namespace App\Seeders;

use App\Models\User;
use App\Services\ThreadIndex;
use DateTimeImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Explicit, additive local-only seeder. Never include in the default seeder. */
final class CrmExistingUsersChatSeeder extends Seeder
{
    public function run(): void
    {
        if (!app()->environment('local','testing')) throw new RuntimeException('Demo chat seeder is blocked outside local/testing.');
        $connection=DB::connection();
        $driver=$connection->getDriverName();
        if (!in_array($driver,['mysql','sqlite'],true)) throw new RuntimeException('Only MySQL/MariaDB and SQLite are supported.');
        if ($driver==='mysql' && !in_array($connection->getConfig('host'),['127.0.0.1','localhost','::1'],true)) {
            throw new RuntimeException('Demo chat seeder requires a local MySQL/MariaDB host.');
        }
        if (!class_exists(CrmChatLoadData::class)) throw new RuntimeException('Install the V5.1 demo seeder patch first.');
        foreach (['users','messages','crm_thread_index'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('Missing table: '.$table.'. Apply pending migrations first.');
        }
        $accounts=CrmChatLoadData::accounts();
        $batchSize=$driver==='sqlite'?100:500;
        [$inserted,$present,$pairCount]=DB::transaction(function () use ($accounts,$batchSize) {
            // Lock in stable order. Never create, promote, activate or reset accounts.
            $users=User::query()->whereIn('email',array_column($accounts,'email'))->orderBy('id')->lockForUpdate()->get()->keyBy('email');
            $ids=[];$ordered=[];
            foreach ($accounts as $account) {
                $u=$users->get($account['email']);
                if (!$u || $u->name!==$account['name'] || $u->role!==$account['role'] || $u->status!=='active' || $u->department!==CrmChatLoadData::DEPARTMENT) {
                    throw new RuntimeException('Missing or changed demo account: '.$account['email'].'. Run/check the V5.1 seeder first. No account was modified.');
                }
                $ids[]=(int)$u->id;$ordered[]=$u;
            }
            // Verify the fixture's allowed pairs match the live authorization method.
            $expected=0;
            for ($a=0;$a<count($ordered);$a++) {
                for ($b=$a+1;$b<count($ordered);$b++) {
                    $shouldAllow=!($accounts[$a]['role']==='employee' && $accounts[$b]['role']==='employee');
                    if ($ordered[$a]->canChat($ordered[$b])!==$shouldAllow || $ordered[$b]->canChat($ordered[$a])!==$shouldAllow) {
                        throw new RuntimeException('Chat permissions differ from this fixture. No messages were written.');
                    }
                    if ($shouldAllow) ++$expected;
                }
            }
            if ($expected!==CrmExistingChatData::PAIRS) throw new RuntimeException('Unexpected number of conversation pairs.');
            $now=new DateTimeImmutable(now()->format('Y-m-d H:i:s'));
            $last=DB::table('messages')->whereIn('sender_id',$ids)->whereIn('recipient_id',$ids)->max('created_at');
            $latestAccount=$ordered[0]->created_at?->format('Y-m-d H:i:s');
            foreach ($ordered as $u) {
                $stamp=$u->created_at?->format('Y-m-d H:i:s');
                if ($stamp!==null && ($latestAccount===null || $stamp>$latestAccount)) $latestAccount=$stamp;
            }
            $start=new DateTimeImmutable(max($last??'1970-01-01 00:00:00',$latestAccount??'1970-01-01 00:00:00'));
            if ($start>$now) throw new RuntimeException('Demo data contains future dates. Check the database/app timezone before seeding.');
            $inserted=0;$present=0;$latest=[];$batch=[];
            $save=function(array $rows) use($ids,&$inserted,&$present,&$latest): void {
                if (!$rows) return;
                $uuids=array_column($rows,'client_id');
                $fetch=static fn()=>DB::table('messages')->whereIn('sender_id',$ids)->whereIn('client_id',$uuids)
                    ->get(['id','sender_id','recipient_id','client_id']);
                $found=$fetch();
                if ($found->count()!==$found->unique('client_id')->count()) throw new RuntimeException('Duplicate fixture IDs detected.');
                $byId=$found->keyBy('client_id');$new=[];
                foreach ($rows as $row) {
                    $old=$byId->get($row['client_id']);
                    if ($old) {
                        if ((int)$old->sender_id!==$row['sender_id'] || (int)$old->recipient_id!==$row['recipient_id']) {
                            throw new RuntimeException('Fixture identifier collision.');
                        }
                        $present++;
                    } else $new[]=$row;
                }
                if ($new) {
                    DB::table('messages')->insert($new);
                    $inserted+=count($new);
                    $found=$fetch();
                }
                if ($found->count()!==count($rows) || $found->unique('client_id')->count()!==count($rows)) throw new RuntimeException('Fixture batch verification failed.');
                foreach ($found as $m) {
                    $key=min($m->sender_id,$m->recipient_id).':'.max($m->sender_id,$m->recipient_id);
                    if (!isset($latest[$key]) || (int)$m->id>(int)$latest[$key]->id) $latest[$key]=$m;
                }
            };
            foreach (CrmExistingChatData::messages($ids,$start,$now) as $row) {
                $batch[]=$row;
                if (count($batch)===$batchSize) {$save($batch);$batch=[];}
            }
            $save($batch);
            if ($inserted+$present!==CrmExistingChatData::COUNT || count($latest)!==CrmExistingChatData::PAIRS) throw new RuntimeException('Unexpected fixture totals.');
            ThreadIndex::upsert($latest);
            return [$inserted,$present,count($latest)];
        },3);
        $this->command?->info('Existing demo users: 50. New users: 0.');
        $this->command?->info("Additional fixture batch: 50000 messages ({$inserted} inserted, {$present} already present).");
        $this->command?->info("Allowed conversation pairs: {$pairCount}; both directions covered. Existing records unchanged.");
    }
}
