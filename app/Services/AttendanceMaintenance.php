<?php
namespace App\Services;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/** Same attendance jobs for CLI and authenticated web traffic. No shell or OS scheduler required for web recovery. */
final class AttendanceMaintenance
{
    private const CADENCE = ['auto_checkout'=>90, 'reconcile'=>330];
    private const LOCK_TTL = ['auto_checkout'=>300, 'reconcile'=>600];

    /** The existing workspace poll already runs every ~30 seconds. No extra HTTP requests. */
    public static function afterResponse(): void
    {
        if (!config('crm.attendance_web_recovery', true)) return;
        // Tests use explicit jobs unless opting into the recovery service directly.
        if (app()->environment('testing')) return;
        app()->terminating(static function (): void { self::recover(); });
    }

    /** Shared, throttled recovery across all authenticated users/tabs. */
    public static function recover(): void
    {
        try {
            if (!config('crm.attendance_web_recovery', true)) return;
            if (!cache()->add('crm:attendance:recovery:tick:v1', 1, 20)) return;
            $now = WorkforceAttendance::now()->getTimestamp();
            $health = AttendanceJobMonitor::health($now);
            foreach (array_keys(self::CADENCE) as $job) {
                if (!self::due($job, $health[$job] ?? [])) continue;
                // A failing checkout must not prevent reconciliation (or vice versa).
                self::run($job, null, true);
            }
        } catch (\Throwable $e) {
            // Never change an attendance response or invent a healthy heartbeat.
            self::reportFailure('Attendance web recovery unavailable.', $e);
        }
    }

    public static function due(string $job, array $health): bool
    {
        if (!isset(self::CADENCE[$job])) return false;
        $status = $health['status'] ?? 'unavailable';
        if (in_array($status, ['running','unavailable','clock_unavailable'], true)) return false;
        if ($status === 'ok') return ($health['age_seconds'] ?? -1) >= self::CADENCE[$job];
        return in_array($status, ['stale','unrecorded','failed','partial'], true);
    }

    /** One mutex per job, shared with the optional cron/task scheduler. */
    public static function run(string $job, ?Command $command = null, bool $recovery = false): int
    {
        if (!isset(self::LOCK_TTL[$job])) throw new \InvalidArgumentException('Unknown attendance job.');
        $lock = null;
        $acquired = false;
        try {
            $lock = cache()->lock('crm:attendance:job:v1:'.$job, self::LOCK_TTL[$job]);
            $acquired = $lock->get();
            if (!$acquired) {
                $command?->line('Attendance job already running.');
                return 0;
            }
            if ($recovery) {
                // Re-read health after claiming the mutex, since a scheduled run may have finished.
                $health = AttendanceJobMonitor::health(WorkforceAttendance::now()->getTimestamp());
                if (!self::due($job, $health[$job] ?? [])) return 0;
                // A genuinely broken job is retried, but never on every request.
                if (!cache()->add('crm:attendance:recovery:attempt:v1:'.$job, 1, (($health[$job]['status']??null)==='partial'&&empty($health[$job]['failed']))?20:($job === 'auto_checkout' ? 60 : 180))) return 0;
            }
            return AttendanceJobMonitor::run($command, $job, static fn(AttendanceJobMonitor $monitor): int =>
                $job === 'auto_checkout' ? self::checkout($monitor,$recovery) : self::reconcile($monitor,$recovery));
        } catch (\Throwable $e) {
            self::reportFailure('Attendance maintenance could not start.', $e, $job);
            $command?->error('Attendance maintenance could not start; check database, cache and verified clock.');
            return 1;
        } finally {
            if ($acquired) {
                try { $lock->release(); } catch (\Throwable $e) { self::reportFailure('Attendance maintenance lock release failed.', $e, $job); }
            }
        }
    }

    private static function reportFailure(string $message, \Throwable $e, ?string $job = null): void
    {
        try { Log::warning($message, ['job'=>$job, 'error_type'=>get_class($e)]); } catch (\Throwable $ignored) {}
    }

    private static function reconcile(AttendanceJobMonitor $monitor,bool $recovery=false): int
    {
        $count=0;
        $query=User::query()->where('role','employee')->where('status','active')->whereNull('deleted_at')
            ->whereExists(fn($q)=>$q->selectRaw('1')->from('crm_shift_schedules')->whereColumn('crm_shift_schedules.user_id','users.id'))
            ->select('users.*');
        $work=function($users)use(&$count,$monitor){
                if(!config('crm.due_reconciliation',true)){foreach($users as $u)$count+=$monitor->attempt($u->id,fn()=>\App\Services\WorkforceAttendance::reconcile($u));return;}
                $now=\App\Services\WorkforceAttendance::now();$ids=$users->pluck('id');
                $versions=\Illuminate\Support\Facades\DB::table('crm_shift_schedules')->whereIn('user_id',$ids)->orderBy('effective_date')->get()->groupBy('user_id');
                $utc=$now->format('Y-m-d');$from=\App\Services\AttendanceMath::date($utc,-1);$to=\App\Services\AttendanceMath::date($utc,1);
                $holidays=array_fill_keys(\Illuminate\Support\Facades\DB::table('crm_workforce_holidays')->whereBetween('work_date',[$from,$to])->pluck('work_date')->all(),true);
                $leaves=\Illuminate\Support\Facades\DB::table('crm_leave_requests')->whereIn('user_id',$ids)->where('status','approved')->where('start_date','<=',$to)->where('end_date','>=',$from)->get(['user_id','start_date','end_date','approved_work_dates'])->groupBy('user_id');
                $open=\Illuminate\Support\Facades\DB::table('crm_attendances')->whereIn('user_id',$ids)->where('status','in_progress')->where('shift_end','<=',\App\Services\AttendanceMath::utc($now))->pluck('user_id')->flip();
                foreach($users as $u)$count+=$monitor->attempt($u->id,function()use($u,$versions,$now,$holidays,$leaves,$open){
                    if($u->attendance_resume_pending||$open->has($u->id)||\App\Services\WorkforceAttendance::needsReconcile($u,$versions->get($u->id,collect()),$now,$holidays,$leaves->get($u->id,collect())->all()))return \App\Services\WorkforceAttendance::reconcile($u);
                    return 0;
                });
            };
        if($recovery)$monitor->webPage('reconcile',$query,$work);else $query->chunkById(100,$work);
        return $count;
    }

    private static function checkout(AttendanceJobMonitor $monitor,bool $recovery=false): int
    {
        $now=\App\Services\WorkforceAttendance::now();$closed=0;
        $query=\Illuminate\Support\Facades\DB::table('crm_attendances')->where('status','in_progress')->where('shift_end','<=',\App\Services\AttendanceMath::utc($now))->where('needs_review',false)->select('id','user_id','shift_end','max_overtime_minutes','clock_in');
        $work=function($rows)use(&$closed,$now,$monitor){
            // Read-only batch projection; corrupt legacy schedules fall back to individual monitored checks.
            try{$cutoffs=\App\Services\WorkforceAttendance::projectedCutoffs($rows);}catch(\Exception $e){$cutoffs=[];}
            foreach($rows as $row)$closed+=$monitor->attempt($row->user_id,function()use($row,$now,$cutoffs){
                if($now<($cutoffs[(int)$row->id]??\App\Services\WorkforceAttendance::cutoff($row)))return 0;
                return \Illuminate\Support\Facades\DB::transaction(function()use($row){$u=User::lockForUpdate()->find($row->user_id);return $u?\App\Services\WorkforceAttendance::expireOpenLocked($u):0;},3);
            });
        };
        if($recovery)$monitor->webPage('auto_checkout',$query,$work);else $query->chunkById(100,$work);
        return $closed;
    }
}
