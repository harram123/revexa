<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Seeders\CrmChatLoadData;
use App\Services\ThreadIndex;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Local-only fixture diagnostics. The default mode never writes to the database. */
final class CrmDemoChatCheck extends Command
{
    protected $signature = 'crm:demo-chat-check {email=admin@crm-load.test : Existing test login email} {--seed-missing : Add labelled test messages only to missing directions between this account and demo users}';
    protected $description = 'Verify the 50-demo-user chat dataset and inspect the selected test login';

    private const PER_DIRECTION = 10;

    public function handle(): int
    {
        if (!app()->environment('local', 'testing')) {
            $this->error('Demo chat diagnostics are restricted to local/testing.');
            return self::FAILURE;
        }
        $connection = DB::connection();
        if (!in_array($connection->getDriverName(), ['mysql', 'sqlite'], true)
            || ($connection->getDriverName() === 'mysql' && !in_array($connection->getConfig('host'), ['localhost', '127.0.0.1', '::1'], true))) {
            $this->error('Use a local MySQL/MariaDB or SQLite test database.');
            return self::FAILURE;
        }
        if (!class_exists(CrmChatLoadData::class)) {
            $this->error('Install the V5.1 fixture patch first.');
            return self::FAILURE;
        }
        foreach (['users','messages','crm_thread_index'] as $table) {
            if (!Schema::hasTable($table)) {
                $this->error('Missing table: '.$table.'. Run pending migrations.');
                return self::FAILURE;
            }
        }
        $email = strtolower(trim((string)$this->argument('email')));
        try {
            $result = DB::transaction(function () use ($email) {
                $accounts = CrmChatLoadData::accounts();
                $emails = array_unique(array_merge(array_column($accounts, 'email'), [$email]));
                $query = User::query()->whereIn('email', $emails)->orderBy('id');
                if ($this->option('seed-missing')) $query->lockForUpdate();
                $users = $query->get()->keyBy('email');
                $target = $users->get($email);
                if (!$target || $target->status !== 'active' || !in_array($target->role, ['admin','hr','employee'], true)) {
                    throw new RuntimeException('Selected login was not found or is not active.');
                }
                $demo = [];
                foreach ($accounts as $account) {
                    $u = $users->get($account['email']);
                    if (!$u || $u->role !== $account['role'] || $u->status !== 'active' || $u->department !== CrmChatLoadData::DEPARTMENT) {
                        throw new RuntimeException('Missing or changed demo account: '.$account['email'].'. No changes made.');
                    }
                    $demo[(int)$u->id] = $u;
                }
                $ids = array_keys($demo);
                $dataset = DB::table('messages')->whereIn('sender_id', $ids)->whereIn('recipient_id', $ids)
                    ->selectRaw('sender_id, recipient_id, COUNT(*) AS total')
                    ->groupBy('sender_id', 'recipient_id')->get();
                $counts = []; $total = 0;
                foreach ($dataset as $row) {
                    $counts[$row->sender_id.':'.$row->recipient_id] = (int)$row->total;
                    $total += (int)$row->total;
                }
                $pairs = 0; $covered = 0; $both = 0;
                foreach ($demo as $a) foreach ($demo as $b) {
                    if ($a->id >= $b->id || !$a->canChat($b) || !$b->canChat($a)) continue;
                    ++$pairs;
                    $ab = $counts[$a->id.':'.$b->id] ?? 0;
                    $ba = $counts[$b->id.':'.$a->id] ?? 0;
                    if ($ab + $ba > 0) ++$covered;
                    if ($ab > 0 && $ba > 0) ++$both;
                }
                $peers = array_filter($demo, fn (User $p) => $target->canChat($p) && $p->canChat($target));
                $targetId = (int)$target->id;
                $peerIds = array_keys($peers);
                $snapshot = function () use ($targetId, $peerIds): array {
                    $out = [];
                    // Two indexed scans, returning at most 2 x 50 grouped rows.
                    foreach ([['sender_id','recipient_id'], ['recipient_id','sender_id']] as $i => [$owner,$peer]) {
                        $rows = DB::table('messages')->where($owner, $targetId)->whereIn($peer, $peerIds)
                            ->selectRaw("{$peer} AS peer_id, COUNT(*) AS total, MAX(id) AS latest_id, SUM(CASE WHEN deleted_at IS NULL AND body IS NOT NULL AND body <> '' THEN 1 ELSE 0 END) AS visible_text")
                            ->groupBy($peer)->get();
                        foreach ($rows as $row) $out[(int)$row->peer_id][$i] = $row;
                    }
                    return $out;
                };
                $before = $snapshot(); $inserted = 0;
                if ($this->option('seed-missing')) {
                    $rows = []; $time = now()->format('Y-m-d H:i:s');
                    $texts = ['Hello! Checking the demo workspace.', 'Can we review the test dashboard?', 'The test checklist is ready.', 'Please verify the sample report.', 'Thanks, checking the demo results.', 'The test update looks good.', 'Could we confirm the sample task?', 'I have reviewed the test notes.', 'Ready for another test.', 'Thank you for testing!'];
                    foreach ($peers as $id => $peer) {
                        foreach ([[$targetId,$id],[$id,$targetId]] as $direction => [$sender,$recipient]) {
                            // Do not add fixtures to a direction already containing visible text.
                            if ((int)($before[$id][$direction]->visible_text ?? 0) > 0) continue;
                            for ($i = 0; $i < self::PER_DIRECTION; ++$i) {
                                $h = hash('sha256', "crm-demo-chat-bridge-v1:{$sender}:{$recipient}:{$i}");
                                $uuid = substr($h,0,8).'-'.substr($h,8,4).'-4'.substr($h,13,3).'-a'.substr($h,17,3).'-'.substr($h,20,12);
                                $rows[] = ['sender_id'=>$sender,'recipient_id'=>$recipient,'client_id'=>$uuid,
                                    'body'=>'[DEMO TEST] '.$texts[($i+$direction*3+$id)%count($texts)],
                                    'created_at'=>$time,'updated_at'=>$time];
                            }
                        }
                    }
                    // Existing messages, including deleted fixtures, are never overwritten or restored.
                    // UUIDs are deterministic, and account locks serialize repeated fixture runs.
                    foreach (array_chunk($rows, 100) as $batch) {
                        $old = DB::table('messages')->whereIn('sender_id', array_unique(array_column($batch,'sender_id')))->whereIn('client_id', array_column($batch,'client_id'))->get(['client_id','sender_id','recipient_id'])->groupBy('client_id');
                        $new = [];
                        foreach ($batch as $row) {
                            $matches = $old->get($row['client_id'], collect());
                            if ($matches->isNotEmpty()) {
                                if ($matches->count() !== 1 || (int)$matches->first()->sender_id !== $row['sender_id'] || (int)$matches->first()->recipient_id !== $row['recipient_id']) throw new RuntimeException('Fixture identifier collision. No changes made.');
                                continue;
                            }
                            $new[] = $row;
                        }
                        if ($new) { DB::table('messages')->insert($new); $inserted += count($new); }
                    }
                }
                $after = $inserted ? $snapshot() : $before;
                $report = []; $index = []; $missing = 0;
                foreach ($peers as $id => $peer) {
                    $sent = (int)($after[$id][0]->total ?? 0);
                    $received = (int)($after[$id][1]->total ?? 0);
                    $sentText = (int)($after[$id][0]->visible_text ?? 0);
                    $receivedText = (int)($after[$id][1]->visible_text ?? 0);
                    if (!$sentText || !$receivedText) ++$missing;
                    $report[] = [$peer->email, $peer->role, $sent, $received, $sentText+$receivedText];
                    $last = max((int)($after[$id][0]->latest_id ?? 0), (int)($after[$id][1]->latest_id ?? 0));
                    if ($last) $index[] = (object)['id'=>$last,'sender_id'=>$targetId,'recipient_id'=>$id];
                }
                if ($this->option('seed-missing')) ThreadIndex::upsert($index);
                return compact('total','pairs','covered','both','target','report','inserted','missing');
            }, 3);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
        $this->info('Demo-to-demo records before this command: '.$result['total']);
        $this->line('Allowed demo pairs: '.$result['pairs'].'; with messages: '.$result['covered'].'; both directions: '.$result['both']);
        $this->line('Selected login: '.$result['target']->email.' ('.$result['target']->role.')');
        $this->table(['Demo contact','Role','Sent by login','Received by login','Visible text total'],$result['report']);
        $this->line('Selected login pairs missing visible text in at least one direction: '.$result['missing']);
        $this->info('New labelled demo messages: '.$result['inserted'].'; no existing messages or users changed.');
        if (!$this->option('seed-missing')) $this->line('Read-only report. For a local test login only, rerun with --seed-missing to fill empty directions.');
        else $this->line('Sign in as the selected login and refresh Messenger. Existing role rules are unchanged.');
        return self::SUCCESS;
    }
}
