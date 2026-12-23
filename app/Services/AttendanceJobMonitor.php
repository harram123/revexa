<?php
namespace App\Services;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB,Log};
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Durable job state; verified UTC epochs, no expiring cache or OS time comparisons. */
final class AttendanceJobMonitor
{
    private const BASIS='verified_utc_v1';
    private const TABLE='crm_attendance_job_states';
    private const JOBS=['reconcile'=>900,'auto_checkout'=>180];
    private int $failed=0;
    private int $processed=0;
    private bool $incomplete=false;
    private ?array $checkpoint=null;

    /** Web fallback processes one bounded ID page. The guarded finish persists progress.
     * Failed accounts are retried in the next sweep; a partial page cannot claim success. */
    public function webPage(string $job,$query,callable $work):int {
        $row=DB::table(self::TABLE)->where('job',$job)->first();
        $cursor=(int)($row->recovery_cursor??0);
        $this->failed=$cursor>0?(int)($row->recovery_failures??0):0;
        $size=max(10,min(100,(int)config('crm.attendance_web_batch',50)));
        $rows=$query->where('id','>',$cursor)->orderBy('id')->limit($size+1)->get();
        $this->incomplete=$rows->count()>$size;
        $page=$rows->take($size);
        $count=$page->isEmpty()?0:(int)$work($page);
        $this->checkpoint=['recovery_cursor'=>$this->incomplete?(int)$page->last()->id:0,'recovery_failures'=>$this->incomplete?$this->failed:0];
        return $count;
    }

    public function attempt(int $id,callable $work):int
    {
        try{$result=(int)$work();$this->processed++;return $result;}
        catch(\Exception $e){
            if($e instanceof HttpExceptionInterface&&$e->getStatusCode()===503)throw $e;
            $this->failed++;
            if($this->failed<=10)Log::warning('Attendance job skipped a failed employee transaction.',['user_id'=>$id,'error_type'=>get_class($e)]);
            return 0;
        }
    }
    private static function epoch(mixed $value):?int
    {
        if(is_string($value)&&preg_match('/^[0-9]{1,12}$/D',$value))$value=(int)$value;
        return is_int($value)&&$value>=1577836800&&$value<4102444800?$value:null;
    }
    private static function fresh(mixed $at,?int $now,int $maxAge):bool
    {
        $at=self::epoch($at);
        if($now===null||$at===null)return false;
        $age=$now-$at;
        return $age>=-5&&$age<$maxAge;
    }
    public static function health(?int $now):array
    {
        $out=[];
        try{$rows=DB::table(self::TABLE)->whereIn('job',array_keys(self::JOBS))->get()->keyBy('job');}
        catch(\Throwable $e){
            foreach(self::JOBS as $job=>$maxAge)$out[$job]=['job'=>$job,'status'=>'unavailable','failed'=>0,'last_success_at'=>null,'age_seconds'=>null];
            return $out;
        }
        foreach(self::JOBS as $job=>$maxAge){
            $run=$rows->get($job);$status=$run->status??'unrecorded';$failed=(int)($run->failed??0);
            $last=self::epoch($run->last_success_epoch??null);
            if(($run->clock_basis??null)!==self::BASIS){$status='unrecorded';$last=null;}
            elseif($status==='failed'||$status==='partial'){/* Keep real failures visible. */}
            elseif($now===null){$status='clock_unavailable';}
            elseif($status==='running'){
                if(!self::fresh($run->started_epoch??null,$now,$maxAge))$status='stale';
            }elseif($status==='ok'){
                if($last!==self::epoch($run->finished_epoch??null)||!self::fresh($last,$now,$maxAge))$status='stale';
            }else{$status='unrecorded';}
            $out[$job]=['job'=>$job,'status'=>$status,'failed'=>$failed,'last_success_at'=>$last,'age_seconds'=>$now!==null&&$last!==null?$now-$last:null];
        }
        return $out;
    }
    public static function summary():array
    {
        try{$now=WorkforceAttendance::now()->getTimestamp();}catch(\Throwable $e){$now=null;}
        return array_values(array_filter(self::health($now),fn($row)=>!in_array($row['status'],['ok','running'],true)));
    }
    /** Claim the latest attempt without deleting the last known successful finish.
     * An older overlapping process cannot overwrite a newer attempt's result. */
    private static function begin(string $job,string $id,?int $started):bool
    {
        try{
            $values=['job'=>$job,'run_id'=>$id,'clock_basis'=>self::BASIS,'status'=>'running','started_epoch'=>$started,'finished_epoch'=>null,'last_success_epoch'=>null,'processed'=>0,'failed'=>0,'changed'=>0];
            DB::table(self::TABLE)->upsert([$values],['job'],['run_id','clock_basis','status','started_epoch','finished_epoch','processed','failed','changed']);
            return true;
        }catch(\Throwable $e){return false;}
    }
    private static function finish(string $job,string $id,array $values):bool
    {
        try{return DB::table(self::TABLE)->where('job',$job)->where('run_id',$id)->update($values)===1;}
        catch(\Throwable $e){return false;}
    }
    public static function run(?Command $command,string $job,callable $work):int
    {
        if(!isset(self::JOBS[$job]))throw new \InvalidArgumentException('Unknown attendance job.');
        $monitor=new self();$id=bin2hex(random_bytes(16));$started=null;$claimed=false;
        try{
            $started=WorkforceAttendance::now()->getTimestamp();
            $claimed=self::begin($job,$id,$started);
            $count=(int)$work($monitor);
            $end=WorkforceAttendance::now()->getTimestamp();
            $status=($monitor->failed||$monitor->incomplete)?'partial':'ok';
            $values=['status'=>$status,'finished_epoch'=>$end,'processed'=>$monitor->processed,'failed'=>$monitor->failed,'changed'=>$count];
            if($monitor->checkpoint!==null)$values+=$monitor->checkpoint;
            if($status==='ok'){
                $values['last_success_epoch']=$end;
                // Successful full CLI sweep supersedes any pending web cursor.
                if($monitor->checkpoint===null&&class_exists(\Illuminate\Support\Facades\Schema::class)&&\Illuminate\Support\Facades\Schema::hasColumn(self::TABLE,'recovery_cursor'))$values+=['recovery_cursor'=>0,'recovery_failures'=>0];
            }
            $persisted=$claimed&&self::finish($job,$id,$values);
            $command?->info(($job==='reconcile'?'New absence/leave records: ':'Auto-closed sessions: ').$count.'. Processed: '.$monitor->processed.'; failed: '.$monitor->failed.'.');
            if($status==='partial')$command?->warn('Partial run; pending or failed employees will be retried. Inspect restricted server logs.');
            if(!$persisted)$command?->warn('Run tracking was not persisted or a newer run started. Check database migrations and scheduler concurrency.');
            return ($monitor->failed||!$persisted)?1:0;
        }catch(\Throwable $e){
            // Clock failure before work still records a failed attempt, not a fabricated UTC timestamp.
            if($started===null)$claimed=self::begin($job,$id,null);
            if($claimed)self::finish($job,$id,['status'=>'failed','finished_epoch'=>null,'processed'=>$monitor->processed,'failed'=>$monitor->failed+1]);
            Log::error('Attendance scheduled job failed.',['job'=>$job,'error_type'=>get_class($e)]);
            $command?->error('Attendance job did not finish. Check crm:doctor, clock access, database and restricted logs.');return 1;
        }
    }
}
