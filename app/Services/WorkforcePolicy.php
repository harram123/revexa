<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
final class WorkforcePolicy {
    public const DEFAULTS=['max_overtime_minutes'=>120,'late_grace_minutes'=>0,'retroactive_leave_days'=>0,'annual_leave_days'=>null,'minimum_work_minutes'=>1];
    public static function all():array {
        $r=app()->bound('request')?request():null;
        if($r&&$r->attributes->has('crm.workforce.policy'))return $r->attributes->get('crm.workforce.policy');
        $values=self::DEFAULTS;
        foreach(DB::table('crm_workforce_settings')->pluck('value','key') as $key=>$value)if(array_key_exists($key,$values))$values[$key]=json_decode($value,true);
        if($r)$r->attributes->set('crm.workforce.policy',$values);
        return $values;
    }
    public static function get(string $key):mixed{return self::all()[$key];}
    public static function holiday(string $date):bool {return DB::table('crm_workforce_holidays')->where('work_date',$date)->exists();}
    public static function snapshot():array{return array_intersect_key(self::all(),array_flip(['max_overtime_minutes','late_grace_minutes','minimum_work_minutes']));}
    public static function value(object $row,string $key):int{return (int)($row->$key??self::DEFAULTS[$key]);}
    public static function allowedOvertime(object $row):int{return min((int)$row->overtime_minutes,self::value($row,'max_overtime_minutes'));}
    public static function assertUnlocked(int $id,string $start,string $end):void {
        abort_if(DB::table('crm_workforce_month_locks')->where('user_id',$id)->whereBetween('month_start',[substr($start,0,7).'-01',substr($end,0,7).'-01'])->exists(),409,'This attendance month has been closed by an administrator.');
    }
    public static function notify(int $id,string $message):void {DB::table('crm_workforce_notifications')->insert(['user_id'=>$id,'message'=>$message,'created_at'=>now(),'updated_at'=>now()]);}

    public static function yearBounds(string $date):array {$year=substr($date,0,4);return [$year.'-01-01',$year.'-12-31'];}
    // Count only assigned working days in the requested calendar-year range. Holidays do not consume leave.
    public static function workingDates($versions,string $start,string $end):array {
        if($start>$end)return [];
        $holidays=DB::table('crm_workforce_holidays')->whereBetween('work_date',[$start,$end])->pluck('work_date')->all();$holidaySet=array_fill_keys($holidays,true);$dates=[];
        for($date=$start;$date<=$end;$date=AttendanceMath::date($date,1))if(!isset($holidaySet[$date])&&WorkforceAttendance::shiftOn($versions,$date))$dates[]=$date;
        return $dates;
    }
    public static function workingDays($versions,string $start,string $end):int{return count(self::workingDates($versions,$start,$end));}
    public static function annualUsed(int $id,$versions,string $yearStart,string $yearEnd,?int $exclude=null):int {
        $q=DB::table('crm_leave_requests')->where('user_id',$id)->where('type','annual')->where('status','approved')->where('start_date','<=',$yearEnd)->where('end_date','>=',$yearStart);
        if($exclude!==null)$q->where('id','!=',$exclude);
        $n=0;foreach($q->get() as $row){
            $dates=ApprovedLeaveDates::snapshot($row);
            $n+=is_array($dates)?count(array_filter($dates,fn($date)=>$date>=$yearStart&&$date<=$yearEnd)):self::workingDays($versions,max($yearStart,$row->start_date),min($yearEnd,$row->end_date));
        }return $n;
    }
}
