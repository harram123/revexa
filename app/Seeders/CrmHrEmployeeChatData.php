<?php

namespace App\Seeders;

use DateTimeImmutable;
use Generator;
use InvalidArgumentException;
use Random\Engine\Mt19937;
use Random\Randomizer;

/** Independent HR-employee fixture batch for the existing demo accounts. */
final class CrmHrEmployeeChatData
{
    public const COUNT = 50000;
    public const PAIRS = 180;

    public static function uuid(int $sequence): string
    {
        $h = hash('sha256', 'team-crm-hr-employee-chat-batch-v56:'.$sequence);
        return substr($h,0,8).'-'.substr($h,8,4).'-4'.substr($h,13,3).'-a'.substr($h,17,3).'-'.substr($h,20,12);
    }

    /** @param int[] $ids IDs ordered as non-admin CrmChatLoadData::accounts(). */
    public static function messages(array $ids, DateTimeImmutable $start, DateTimeImmutable $end): Generator
    {
        $accounts = array_values(array_filter(CrmChatLoadData::accounts(),fn($a)=>$a['role']!=='admin'));
        if (count($ids)!==49 || count(array_unique($ids))!==49 || $end<$start) {
            throw new InvalidArgumentException('Expected 49 unique HR/employee demo IDs and a valid time interval.');
        }
        $pairs=[];
        for ($a=0;$a<49;$a++) {
            for ($b=$a+1;$b<49;$b++) {
                if ($accounts[$a]['role']===$accounts[$b]['role']) continue;
                $pairs[]=[$a,$b];
            }
        }
        if (count($pairs)!==self::PAIRS) throw new InvalidArgumentException('Unexpected demo role distribution.');
        $rng=new Randomizer(new Mt19937(20261157));
        $topics=['dashboard update','weekly report','client follow-up','support ticket','design review','team meeting','attendance report','project checklist','new feature','testing results','document review','training session','delivery schedule','task assignment','quality review','work progress','profile update','release checklist'];
        $openers=['Hi! Can we discuss the %s?','Good morning. Any update on the %s?','Could you check the %s when you have a moment?','Please confirm the status of the %s.','Assalam o alaikum! Have you reviewed the %s?'];
        $answers=['Sure, I am checking the %s now.','Yes, I have reviewed the %s.','I am working on the %s and will update you.','The %s is almost ready.','Received. I will check the %s shortly.'];
        $follow=['Thanks, please let me know if anything is pending.','Great! Could you share the final update?','Perfect, I will check back later.','Please flag any issue you find.','Sounds good, let me know when it is ready.'];
        $closures=['Will do. Thank you!','Everything looks good. 👍','Noted, I will follow up.','Absolutely, thanks for checking.','Done, please review when available.','Thank you for your help! 🙏'];
        $seq=0;
        $span=$end->getTimestamp()-$start->getTimestamp();
        $fmt=static fn(int $ts): string => $start->setTimestamp($ts)->format('Y-m-d H:i:s');
        $pick=static fn(array $items): string => $items[$rng->getInt(0,count($items)-1)];
        $covered=0;
        while ($seq<self::COUNT) {
            // Cover all allowed conversations before choosing additional random threads.
            [$a,$b]=$pairs[$covered<self::PAIRS?$covered++:$rng->getInt(0,self::PAIRS-1)];
            if ($rng->getInt(0,1)) [$a,$b]=[$b,$a];
            $topic=$pick($topics);
            $exchange=[sprintf($pick($openers),$topic),sprintf($pick($answers),$topic),$pick($follow),$pick($closures)];
            $length=$rng->getInt(2,4);
            for ($turn=0;$turn<$length && $seq<self::COUNT;$turn++) {
                ++$seq;
                $sender=$turn%2===0?$ids[$a]:$ids[$b];
                $recipient=$turn%2===0?$ids[$b]:$ids[$a];
                // New messages follow the existing chat timeline and never have future dates.
                $created=$start->getTimestamp()+intdiv(($seq-1)*$span,self::COUNT-1);
                $receipt=$rng->getInt(1,100);
                $delivered=$receipt<=92?min($end->getTimestamp(),$created+$rng->getInt(1,90)):null;
                $read=$receipt<=76?min($end->getTimestamp(),$delivered+$rng->getInt(1,180)):null;
                yield [
                    'sender_id'=>$sender,'recipient_id'=>$recipient,'client_id'=>self::uuid($seq),
                    'body'=>'[Demo] '.$exchange[$turn],
                    'delivered_at'=>$delivered===null?null:$fmt($delivered),
                    'read_at'=>$read===null?null:$fmt($read),
                    'created_at'=>$fmt($created),'updated_at'=>$fmt($read??$delivered??$created),
                ];
            }
        }
    }
}
