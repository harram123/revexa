<?php
namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;

/** Database instants are UTC; the work date belongs to the employee's shift timezone. */
final class AttendanceMath
{
    public static function instant(string $value): DateTimeImmutable { return new DateTimeImmutable($value, new DateTimeZone('UTC')); }
    public static function utc(DateTimeImmutable $value): string { return $value->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'); }
    /** One accounting convention: discard seconds from both UTC endpoints, then subtract.
     * Keep exact timestamps for audit, ordering, action eligibility and overlap validation.
     * Do not round each worked segment using elapsed seconds: that loses minutes across breaks.
     */
    public static function minuteIndex(DateTimeImmutable $instant): int {
        $seconds=$instant->getTimestamp();
        return intdiv($seconds,60)-($seconds<0&&$seconds%60!==0?1:0);
    }
    public static function minutes(DateTimeImmutable $start, DateTimeImmutable $end): int {
        return max(0,self::minuteIndex($end)-self::minuteIndex($start));
    }
    public static function lateMinutes(object $row,DateTimeImmutable $in,int $grace=0):int {
        return max(0,min((int)$row->scheduled_minutes,self::minutes(self::instant($row->shift_start),$in))-max(0,$grace));
    }
    /** Gross regular and post-shift windows, shared by checkout, live reads and corrections. */
    public static function grossMinutes(object $row,DateTimeImmutable $in,DateTimeImmutable $out):array {
        $start=self::instant($row->shift_start);$end=self::instant($row->shift_end);
        return [self::minutes(max($start,$in),min($out,$end)),self::minutes(max($end,$in),$out)];
    }
    /** Split recorded breaks at the same minute boundaries as gross work. */
    public static function breakMinutes(object $row,DateTimeImmutable $in,DateTimeImmutable $out,iterable $breaks):array {
        $workStart=max(self::instant($row->shift_start),$in);$end=self::instant($row->shift_end);
        $regular=0;$overtime=0;
        foreach($breaks as $break){
            $from=max($workStart,self::instant($break->started_at));
            $to=min($out,$break->ended_at?self::instant($break->ended_at):$out);
            $regular+=self::minutes($from,min($to,$end));
            $overtime+=self::minutes(max($from,$end),$to);
        }
        return [$regular,$overtime];
    }
    public static function payableMinutes(int $regular,int $approvedOvertime):int {
        return $regular+$approvedOvertime;
    }
    public static function durationLabel(int $minutes): string {
        $minutes=max(0,$minutes);return intdiv($minutes,60).' hr '.($minutes%60).' min';
    }
    public static function date(string $date, int $offset): string { return self::instant($date)->modify(sprintf('%+d days',$offset))->format('Y-m-d'); }
    /** Resolve wall time explicitly, preserving the existing PHP timezone policy.
     * Gap times move forward by the transition gap; folds retain PHP's chosen occurrence.
     * Diagnostics let staff distinguish these cases without rewriting historical UTC rows.
     */
    public static function wallTime(string $date,string $time,DateTimeZone $tz): array {
        $wall=$date.' '.substr($time,0,5);
        $resolved=new DateTimeImmutable($date.' '.$time,$tz);
        $naive=new DateTimeImmutable($wall,new DateTimeZone('UTC'));
        $matches=[];
        foreach($tz->getTransitions($naive->getTimestamp()-172800,$naive->getTimestamp()+172800) ?: [] as $transition){
            $candidate=(new DateTimeImmutable('@'.($naive->getTimestamp()-$transition['offset'])))->setTimezone($tz);
            if($candidate->format('Y-m-d H:i')===$wall)$matches[$candidate->getTimestamp()]=true;
        }
        return ['instant'=>$resolved,'status'=>$resolved->format('Y-m-d H:i')!==$wall?'gap':(count($matches)>1?'fold':'normal')];
    }
    public static function shift(string $date, string $zone, array $day): array {
        $tz = new DateTimeZone($zone);
        $start = self::wallTime($date,$day['start'],$tz)['instant'];
        $endDate = $day['end'] <= $day['start'] ? self::date($date,1) : $date;
        $end = self::wallTime($endDate,$day['end'],$tz)['instant'];
        return ['work_date'=>$date,'timezone'=>$zone,'shift_start'=>self::utc($start),'shift_end'=>self::utc($end),
            'scheduled_minutes'=>self::minutes($start,$end),'break_allowance_minutes'=>(int)$day['break_minutes']];
    }
    /** Inspect actual UTC intervals around known timezone transitions, without changing historical policy. */
    public static function scheduleTransitionIssues(string $effective,string $zone,array $days,?string $until=null): array {
        $tz=new DateTimeZone($zone);$start=self::instant($effective);$end=$start->modify('+2 years');
        if($until)$end=min($end,self::instant($until));
        $byDay=array_column($days,null,'day');$issues=[];
        $transitions=$tz->getTransitions($start->modify('-3 days')->getTimestamp(),$end->modify('+3 days')->getTimestamp())?:[];
        foreach(array_slice($transitions,1) as $transition){
            $date=(new DateTimeImmutable('@'.$transition['ts']))->setTimezone($tz)->format('Y-m-d');$previous=null;
            for($i=-3;$i<=3;$i++){
                $d=self::date($date,$i);if($d<$effective||($until&&$d>=$until))continue;
                $day=$byDay[(int)self::instant($d)->format('N')]??null;if(!$day)continue;
                $shift=self::shift($d,$zone,$day);
                if($shift['scheduled_minutes']<=(int)$day['break_minutes'])$issues[]="$d: DST makes the shift shorter than or equal to its break allowance.";
                if($previous&&$previous['shift_end']>$shift['shift_start'])$issues[]="$d: DST causes overlapping shifts.";
                $previous=$shift;
            }
        }
        return array_values(array_unique($issues));
    }
    public static function ended(array $shift, DateTimeImmutable $now): bool {
        return $now >= self::instant($shift['shift_end']);
    }
    public static function canCheckIn(array $shift, DateTimeImmutable $now): bool {
        return !self::ended($shift,$now) && $now >= self::instant($shift['shift_start'])->modify('-15 minutes');
    }
    public static function calculate(object $row, DateTimeImmutable $out, iterable $breaks, bool $includeLiveWork=false): array {
        $in=self::instant($row->clock_in);
        [$regularGross,$overtimeGross]=self::grossMinutes($row,$in,$out);
        [$regularBreak,$overtimeBreak]=self::breakMinutes($row,$in,$out,$breaks);
        $totals=self::allocate($row,$regularGross,$overtimeGross,$regularBreak,$overtimeBreak)+[
            'late_minutes'=>self::lateMinutes($row,$in)];
        // Legacy accounting fields are a hypothetical checkout estimate in live responses.
        // The live worked duration removes actual breaks only, not the unused allowance.
        // Opt-in only: checkout and corrections must never write this display-only field.
        if($includeLiveWork)$totals['live_regular_minutes']=max(0,$regularGross-$regularBreak);
        return $totals;
    }
    /** The configured minimum break belongs to the regular shift; actual overtime breaks reduce overtime. */
    public static function allocate(object $row,int $regularGross,int $overtimeGross,int $regularBreak,int $overtimeBreak):array {
        $regularDeduction=min($regularGross,max((int)$row->break_allowance_minutes,$regularBreak));
        $overtimeDeduction=min($overtimeGross,$overtimeBreak);
        return ['actual_break_minutes'=>$regularBreak+$overtimeBreak,'deducted_break_minutes'=>$regularDeduction+$overtimeDeduction,
            'regular_minutes'=>$regularGross-$regularDeduction,'overtime_minutes'=>$overtimeGross-$overtimeDeduction];
    }
}
