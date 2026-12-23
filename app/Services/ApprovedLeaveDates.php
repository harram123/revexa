<?php
namespace App\Services;

/** Immutable approved dates. Null/malformed legacy snapshots retain the old range rule. */
final class ApprovedLeaveDates
{
    public static function snapshot(object $leave): ?array
    {
        $raw=$leave->approved_work_dates??null;
        if(!is_string($raw))return null;
        $dates=json_decode($raw,true);
        if(!is_array($dates)||!array_is_list($dates))return null;
        foreach($dates as $date){
            if(!is_string($date)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)||$date<$leave->start_date||$date>$leave->end_date)return null;
            [$y,$m,$d]=array_map('intval',explode('-',$date));if(!checkdate($m,$d,$y))return null;
        }
        return array_values(array_unique($dates));
    }
    public static function covers(object $leave,string $date):bool
    {
        if($date<$leave->start_date||$date>$leave->end_date)return false;
        $dates=self::snapshot($leave);
        return $dates===null||in_array($date,$dates,true);
    }
}
