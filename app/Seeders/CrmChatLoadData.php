<?php

namespace App\Seeders;

use DateTimeImmutable;
use Generator;
use Random\Engine\Mt19937;
use Random\Randomizer;

/** Deterministic, synthetic-only fixtures. No database access or application events. */
final class CrmChatLoadData
{
    public const COUNT = 50000;
    public const PASSWORD = 'CrmLoadTest!2026';
    public const DEPARTMENT = 'CRM Load Test v1';

    public static function accounts(): array
    {
        $accounts = [['name'=>'Load Test Admin', 'email'=>'admin@crm-load.test', 'role'=>'admin']];
        for ($i=1; $i<=4; $i++) {
            $n = sprintf('%02d', $i);
            $accounts[] = ['name'=>"Load Test HR {$n}", 'email'=>"hr{$n}@crm-load.test", 'role'=>'hr'];
        }
        for ($i=1; $i<=45; $i++) {
            $n = sprintf('%02d', $i);
            $accounts[] = ['name'=>"Load Test Employee {$n}", 'email'=>"employee{$n}@crm-load.test", 'role'=>'employee'];
        }
        return $accounts;
    }

    public static function uuid(int $sequence): string
    {
        $h = hash('sha256', 'team-crm-load-fixture-v1-message:'.$sequence);
        return substr($h,0,8).'-'.substr($h,8,4).'-4'.substr($h,13,3).'-a'.substr($h,17,3).'-'.substr($h,20,12);
    }

    /** @param array<int,int> $ids User IDs ordered exactly as accounts(). */
    public static function messages(array $ids, DateTimeImmutable $anchor): Generator
    {
        $accounts = self::accounts();
        if (count($ids)!==50 || count(array_unique($ids))!==50) {
            throw new \InvalidArgumentException('Expected 50 distinct demo users.');
        }
        $pairs=[];
        for ($a=0; $a<50; $a++) {
            for ($b=$a+1; $b<50; $b++) {
                if ($accounts[$a]['role']==='employee' && $accounts[$b]['role']==='employee') continue;
                $pairs[]=[$a,$b];
            }
        }
        $random=new Randomizer(new Mt19937(20261125));
        $texts=[
            'Good morning! How is your day going?', 'Can you share an update on the task?',
            'I have completed the assigned work.', 'Thank you for the information.',
            'Please review the latest changes.', 'I will check and get back to you.',
            'The meeting is confirmed.', 'Could you clarify the requirements?',
            'I am available for a quick discussion.', 'Everything is working as expected.',
            'Please send the updated report.', 'The schedule has been updated.',
            'I have reviewed the document.', 'Thanks, I will follow up tomorrow.',
            'Let me know if you need any help.', 'Please confirm once you receive this.',
            'The issue has been resolved.', 'I will finish this before the deadline.',
            'Can we discuss the next steps?', 'Sounds good. Thank you!',
            'Please check the dashboard.', 'I have a question about the new workflow.',
            'Received. I will take care of it.', 'The team is ready for the next task.',
            'Testing the CRM message search.', 'Could we schedule a short call?',
            'I have updated my profile.', 'Please review this when you are available.',
            'Great work, team!', 'All tasks are on track.',
        ];
        $end=$anchor->getTimestamp();
        $span=30*86400;
        for ($i=1; $i<=self::COUNT; $i++) {
            // Every permitted pair has at least one message, then random pairs/directions.
            [$a,$b]=$pairs[$i<=count($pairs) ? $i-1 : $random->getInt(0,count($pairs)-1)];
            if ($random->getInt(0,1)) [$a,$b]=[$b,$a];
            $created=$end-$span+intdiv(($i-1)*$span,self::COUNT);
            $receipt=$random->getInt(1,100);
            $delivered=$receipt<=90 ? min($end,$created+$random->getInt(1,90)) : null;
            $read=$receipt<=70 ? min($end,$delivered+$random->getInt(1,180)) : null;
            $fmt=static fn(int $ts): string => $anchor->setTimestamp($ts)->format('Y-m-d H:i:s');
            yield [
                'sender_id'=>$ids[$a], 'recipient_id'=>$ids[$b], 'client_id'=>self::uuid($i),
                'body'=>$texts[$random->getInt(0,count($texts)-1)].($i%7===0 ? ' [Demo task '.($i%250+1).']' : ''),
                'delivered_at'=>$delivered===null?null:$fmt($delivered),
                'read_at'=>$read===null?null:$fmt($read),
                'created_at'=>$fmt($created), 'updated_at'=>$fmt($read??$delivered??$created),
            ];
        }
    }
}
