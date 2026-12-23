<?php
namespace App\Services;

use App\Models\User;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class WorkforceAttendance
{
    public static function now(): DateTimeImmutable {
        try { return app(AttendanceClock::class)->now(); }
        catch (\RuntimeException $e) { abort(503, $e->getMessage()); }
    }
    public static function clockSource(): string { return app(AttendanceClock::class)->source(); }
    public static function stamp(): string { return AttendanceMath::utc(self::now()); }
    public static function today(string $zone, ?DateTimeImmutable $at=null): string { return ($at??self::now())->setTimezone(new DateTimeZone($zone))->format('Y-m-d'); }
    public static function validateSchedule(array $input): array {
        $d=Validator::make($input,[
            'timezone'=>'required|string|max:64|timezone','days'=>'required|array|min:1|max:7',
            'days.*'=>'required|array:day,start,end,break_minutes','days.*.day'=>'required|integer|between:1,7|distinct',
            'days.*.start'=>'required|date_format:H:i','days.*.end'=>'required|date_format:H:i',
            'days.*.break_minutes'=>'required|integer|min:0|max:1439',
        ])->validate();
        $ranges=[];
        foreach($d['days'] as &$day) {
            $day['day']=(int)$day['day']; $day['break_minutes']=(int)$day['break_minutes'];
            $minute=fn($v)=>(int)substr($v,0,2)*60+(int)substr($v,3,2);
            $s=$minute($day['start']); $e=$minute($day['end']);
            if($s===$e) throw ValidationException::withMessages(['days'=>'Shift start and end must be different.']);
            if($e<$s)$e+=1440;
            if($day['break_minutes']>=$e-$s) throw ValidationException::withMessages(['days'=>'Break allowance must be shorter than its shift.']);
            $ranges[]=[$s+($day['day']-1)*1440,$e+($day['day']-1)*1440,$day['day']];
        } unset($day);
        foreach($ranges as $i=>$a)foreach($ranges as $j=>$b)if($i!==$j)foreach([-10080,0,10080] as $offset)if($a[0]<$b[1]+$offset&&$a[1]>$b[0]+$offset){ $names=[1=>'Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday']; $overlap=min($a[1],$b[1]+$offset)-max($a[0],$b[0]+$offset); throw ValidationException::withMessages(['days'=>$names[$a[2]].' and '.$names[$b[2]].' overlap by '.$overlap.' minutes. Adjust the shift times, including next-day end times.']); }
        usort($d['days'],fn($a,$b)=>$a['day']<=>$b['day']); return $d;
    }
    public static function schedules(int $id) { return DB::table('crm_shift_schedules')->where('user_id',$id)->orderBy('effective_date')->get(); }
    public static function scheduleContext($versions,DateTimeImmutable $now):array {
        $active=$versions->last(fn($s)=>$s->effective_date<=self::today($s->timezone,$now));
        $upcoming=$versions->first(fn($s)=>$s->effective_date>self::today($s->timezone,$now));
        $zone=$active?->timezone??$upcoming?->timezone??'UTC';
        $date=self::today($zone,$now);
        return ['active_schedule'=>$active?self::serializeSchedule($active):null,'upcoming_schedule'=>$upcoming?self::serializeSchedule($upcoming):null,
            'schedule_local_date'=>$date,'schedule_timezone'=>$zone,'today_shift'=>$active?self::shiftFor($active,$date):null];
    }
    // Advisory preview for staff. The actual assignment is checked again under the employee lock.
    public static function immediateAssignmentPreview($versions,DateTimeImmutable $now):array {
        $context=self::scheduleContext($versions,$now);
        $latest=$versions->last();$date=$context['schedule_local_date'];$old=$context['today_shift'];
        $draft=$latest?self::shiftFor($latest,self::today($latest->timezone,$now)):null;
        return ['date'=>$date,'old_shift_ended'=>$old!==null&&AttendanceMath::ended($old,$now),
            'saved_schedule_id'=>$latest?(int)$latest->id:null,'saved_schedule_effective_date'=>$latest?->effective_date,
            'saved_schedule_signature'=>$latest?self::scheduleSignature($latest):null,
            'saved_today_shift'=>$draft,'same_local_date'=>!$latest||self::today($latest->timezone,$now)===$date,
            'saved_today_ended'=>$draft!==null&&AttendanceMath::ended($draft,$now)];
    }
    private static function scheduleSignature(object $s):string {
        return hash('sha256',json_encode([(int)$s->id,$s->effective_date,$s->timezone,json_decode($s->days,true)],JSON_THROW_ON_ERROR));
    }
    public static function shiftFor($s,string $date): ?array {
        $weekday=(int)AttendanceMath::instant($date)->format('N');
        foreach(json_decode($s->days,true) as $day) if((int)$day['day']===$weekday) return AttendanceMath::shift($date,$s->timezone,$day)+['schedule_id'=>$s->id,'user_id'=>$s->user_id];
        return null;
    }
    public static function shiftOn($versions,string $date): ?array {
        $s=$versions->last(fn($s)=>$s->effective_date<=$date);
        return $s?self::shiftFor($s,$date):null;
    }
    public static function assign(User $employee, User $actor, array $data): object {
        $d=self::validateSchedule($data);
        $timing=Validator::make($data,[
            'effective_mode'=>'sometimes|required|in:immediate,next_working_day,custom',
            'effective_date'=>'required_if:effective_mode,custom|nullable|date_format:Y-m-d',
            'reschedule_reason'=>'nullable|string|max:2000',
            'expected_today'=>'nullable|date_format:Y-m-d',
            'saved_schedule_signature'=>'nullable|string|size:64',
        ])->validate();
        self::now();
        return DB::transaction(function()use($employee,$actor,$d,$timing){
            $actor=WorkspacePermissions::lockedStaff($actor,'shift.assign');
            $u=User::lockForUpdate()->findOrFail($employee->id); abort_unless($u->role==='employee'&&!$u->deleted_at,422,'Select an existing employee.');
            DepartmentAccess::check($actor,$u);
            $versions=self::schedules($u->id); $latest=$versions->last();
            $now=self::now(); $today=self::today($d['timezone'],$now);
            $active=$versions->last(fn($s)=>$s->effective_date<=self::today($s->timezone,$now));
            $oldToday=$active?self::today($active->timezone,$now):$today;
            $mode=$timing['effective_mode']??null;
            $draft=(object)['id'=>0,'user_id'=>$u->id,'timezone'=>$d['timezone'],'days'=>json_encode($d['days'])];
            $invalid=static function(string $message):never {throw ValidationException::withMessages(['effective_date'=>$message]);};
            if($mode===null){
                // Preserve existing invitation and API clients' default scheduling behaviour.
                $effective=$latest?max($latest->effective_date,AttendanceMath::date(max(self::today($latest->timezone,$now),$today),1)):$today;
                if(!$latest){$first=self::shiftFor($draft,$effective);if($first&&AttendanceMath::ended($first,$now))$effective=AttendanceMath::date($effective,1);}
                if(!$latest&&$u->joining_date)$effective=max($effective,(string)$u->joining_date);
            }elseif($mode==='immediate'){
                if($oldToday!==$today)$invalid('The old and new timezones have different local dates. Choose a future effective date to preserve attendance.');
                if(isset($timing['expected_today'])&&$timing['expected_today']!==$today)$invalid('The employee local date changed. Reopen the shift editor and review the new date before saving.');
                if(isset($timing['saved_schedule_signature'])){
                    if(!$latest||!hash_equals(self::scheduleSignature($latest),$timing['saved_schedule_signature'])||$latest->timezone!==$d['timezone']||json_decode($latest->days,true)!=$d['days'])$invalid('The saved schedule changed. Reopen the shift editor and review it before applying today.');
                }
                $effective=$today;
            }elseif($mode==='next_working_day'){
                $effective=AttendanceMath::date(max($today,$oldToday),1);
                if($u->joining_date)$effective=max($effective,(string)$u->joining_date);
                // At least one weekday is required by validation. Skip company holidays too.
                $found=false;
                for($i=0;$i<366;$i++,$effective=AttendanceMath::date($effective,1)){
                    if(self::shiftFor($draft,$effective)&&!WorkforcePolicy::holiday($effective)){$found=true;break;}
                }
                if(!$found)$invalid('No working day was found in the next year. Choose a custom date.');
            }else{
                $effective=$timing['effective_date'];
                if($effective<=max($today,$oldToday))$invalid('Choose a future date, or select Immediately for today. Past dates are not allowed.');
            }
            // Today is the only date that may be explicitly rescheduled after an old shift ended.
            // Reuse only an untouched, system-derived absence; never erase worked or reviewed attendance.
            $replacement=null;$rescheduleReason=null;$previousToday=null;
            if($mode==='immediate'){
                $previousToday=self::shiftOn($versions,$today);
                $newToday=self::shiftFor($draft,$today);
                $todayRecord=DB::table('crm_attendances')->where('user_id',$u->id)->where('work_date',$today)->lockForUpdate()->first();
                $oldEnded=$previousToday&&AttendanceMath::ended($previousToday,$now)&&!WorkforcePolicy::holiday($today);
                if($newToday&&AttendanceMath::ended($newToday,$now))$invalid('The new shift has already ended today. Choose a future date.');
                if(self::open($u->id))$invalid('An attendance session is still open. Close or resolve it before applying a same-day shift change.');
                if(self::leave($u->id,$today))$invalid('Approved leave exists today. Choose a future date to preserve the leave record.');
                if($oldEnded||$todayRecord){
                    $rescheduleReason=trim((string)($timing['reschedule_reason']??''));
                    if(!$newToday||!$previousToday||WorkforcePolicy::holiday($today))$invalid('Today is not eligible for a same-day reschedule. Choose a future date.');
                    if(!$actor->allowsWorkspace('attendance.correct'))$invalid('Rescheduling an ended shift or existing absence requires attendance correction permission.');
                    if(strlen($rescheduleReason)<5)throw ValidationException::withMessages(['reschedule_reason'=>"Today's previous shift ended or attendance exists. Enter a reason to reschedule an unused automatic absence."]);
                    if($todayRecord){
                        $replacement=self::emptyAbsence(DB::table('crm_attendances'))->where('id',$todayRecord->id)
                            ->where('schedule_id',$previousToday['schedule_id'])->where('timezone',$previousToday['timezone'])
                            ->where('shift_start',$previousToday['shift_start'])->where('shift_end',$previousToday['shift_end'])
                            ->where('scheduled_minutes',$previousToday['scheduled_minutes'])->where('break_allowance_minutes',$previousToday['break_allowance_minutes'])
                            ->where('needs_review',false)->whereNull('close_reason')->whereNull('corrected_at')->whereNull('overtime_note')
                            ->whereNull('proposed_overtime_minutes')->whereNull('overtime_verified_by')->whereNull('overtime_verified_at')
                            ->whereNull('overtime_verification_reason')->whereNull('overtime_verification_token')
                            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('crm_attendance_corrections')->whereColumn('crm_attendance_corrections.attendance_id','crm_attendances.id'))->first();
                        if(!$replacement)$invalid('Today already has worked, reviewed or otherwise protected attendance. It cannot be rescheduled here.');
                    }
                }
            }
            $existing=$versions->firstWhere('effective_date',$effective);
            if($existing){
                $used=DB::table('crm_attendances')->where('schedule_id',$existing->id);
                if($replacement)$used->where('id','!=',$replacement->id);
                if($used->exists())throw ValidationException::withMessages(['schedule'=>'A shift has already been recorded under this schedule. Choose another effective date.']);
            }
            $next=$versions->first(fn($s)=>$s->effective_date>$effective);
            $transitionIssues=AttendanceMath::scheduleTransitionIssues($effective,$d['timezone'],$d['days'],$next?->effective_date);
            if($transitionIssues)throw ValidationException::withMessages(['days'=>implode(' ',array_slice($transitionIssues,0,3))]);
            // A schedule edit cannot add/remove working dates already approved as leave.
            $leaveQuery=DB::table('crm_leave_requests')->where('user_id',$u->id)->where('status','approved')->where('end_date','>=',$effective);
            if($next)$leaveQuery->where('start_date','<',$next->effective_date);
            foreach($leaveQuery->get() as $approved){
                $start=max($effective,$approved->start_date);
                $end=$next?min($approved->end_date,AttendanceMath::date($next->effective_date,-1)):$approved->end_date;
                $oldDates=ApprovedLeaveDates::snapshot($approved)??WorkforcePolicy::workingDates($versions,$start,$end);
                $holidays=array_fill_keys(DB::table('crm_workforce_holidays')->whereBetween('work_date',[$start,$end])->pluck('work_date')->all(),true);
                for($date=$start;$date<=$end;$date=AttendanceMath::date($date,1)){
                    $was=in_array($date,$oldDates,true);$will=!isset($holidays[$date])&&self::shiftFor($draft,$date)!==null;
                    if($was!==$will)$invalid('This schedule would change approved leave working dates. Resolve the approved leave first or choose a different effective date.');
                }
            }
            if($mode!==null){
                if($u->joining_date&&$effective<(string)$u->joining_date)$invalid('The effective date cannot be before the employee joining date.');
                $records=DB::table('crm_attendances')->where('user_id',$u->id)->where('work_date','>=',$effective);
                if($next)$records->where('work_date','<',$next->effective_date);
                if($replacement)$records->where('id','!=',$replacement->id);
                if($records->exists())$invalid('Attendance already exists in the affected date range. Choose a later date; recorded attendance cannot be changed here.');
                $locks=DB::table('crm_workforce_month_locks')->where('user_id',$u->id)->where('month_start','>=',substr($effective,0,7).'-01');
                if($next)$locks->where('month_start','<=',substr(AttendanceMath::date($next->effective_date,-1),0,7).'-01');
                if($locks->exists())$invalid('The affected date range includes a closed attendance month. Choose another date.');
            }
            // Check both version boundaries, including large timezone offsets and overnight shifts.
            if($mode===null){
                $old=self::shiftOn($versions,AttendanceMath::date($effective,-1));
                $new=self::shiftFor($draft,$effective);
                if($old&&$new&&$old['shift_end']>$new['shift_start'])$invalid('The first new shift overlaps the previous overnight shift. Adjust its start or working days.');
            }else{
            foreach([-3,-2,-1] as $before){
                $old=self::shiftOn($versions,AttendanceMath::date($effective,$before));
                foreach([0,1,2] as $after){
                    $date=AttendanceMath::date($effective,$after);
                    if($next&&$date>=$next->effective_date)continue;
                    $new=self::shiftFor($draft,$date);
                    if($old&&$new&&$old['shift_end']>$new['shift_start'])$invalid('The new shift overlaps or precedes a previous shift. Adjust the start, timezone or working days.');
                }
            }
            if($next){
                foreach([-3,-2,-1] as $before){
                    $date=AttendanceMath::date($next->effective_date,$before);
                    if($date<$effective)continue;
                    $new=self::shiftFor($draft,$date);
                    foreach([0,1,2] as $after){
                        $future=self::shiftOn($versions,AttendanceMath::date($next->effective_date,$after));
                        if($new&&$future&&$new['shift_end']>$future['shift_start'])$invalid('The new schedule conflicts with a later saved assignment. Adjust the effective date or shift times.');
                    }
                }
            }
            }
            $values=['timezone'=>$d['timezone'],'days'=>json_encode($d['days']),'assigned_by'=>$actor->id,'updated_at'=>self::stamp()];
            // Re-evaluate an unused version or an explicitly audited current-day absence under the new schedule.
            if($existing){if($mode!==null)$values['reconciled_through']=null;DB::table('crm_shift_schedules')->where('id',$existing->id)->update($values);}
            else DB::table('crm_shift_schedules')->insert($values+['user_id'=>$u->id,'effective_date'=>$effective,'created_at'=>self::stamp()]);
            $saved=DB::table('crm_shift_schedules')->where('user_id',$u->id)->where('effective_date',$effective)->first();
            if($replacement){
                $shift=self::shiftFor($saved,$today);
                // Preserve the ID, original creation date, policy snapshot and all evidence.
                // This derived absence is premature under the new shift; the existing check-in
                // path reuses it, or it becomes visible as absent only after the new shift ends.
                $stamp=AttendanceMath::utc($now);
                $changes=$shift+['updated_at'=>$stamp];
                DB::table('crm_attendances')->where('id',$replacement->id)->update($changes);
                DB::table('crm_attendance_corrections')->insert(['attendance_id'=>$replacement->id,'actor_id'=>$actor->id,'reason'=>$rescheduleReason,
                    'before'=>json_encode(['record'=>$replacement,'kind'=>'same_day_shift_reschedule'],JSON_THROW_ON_ERROR),
                    'after'=>json_encode(array_replace((array)$replacement,$changes),JSON_THROW_ON_ERROR),'created_at'=>$stamp,'updated_at'=>$stamp]);
            }
            self::log($actor->id,'attendance.schedule_assigned',['employee_id'=>$u->id,'effective_date'=>$effective,'effective_mode'=>$mode??'legacy','timezone'=>$d['timezone'],'days'=>$d['days']]);
            if($rescheduleReason!==null)self::log($actor->id,'attendance.same_day_shift_rescheduled',['employee_id'=>$u->id,'work_date'=>$today,'reason'=>$rescheduleReason,'previous_shift'=>$previousToday,'previous_assignment'=>$existing?self::serializeSchedule($existing):null,'new_shift'=>self::shiftFor($saved,$today),'attendance_id'=>$replacement?->id]);
            return $saved;
        },3);
    }
    // Called when a pending employee first activates: never record pre-activation absences.
    public static function resume(User $u): void {
        if($u->role!=='employee')return;
        $versions=self::schedules($u->id);if($versions->isEmpty())return;
        try{self::now();}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){if($e->getStatusCode()!==503)throw $e;DB::table('users')->where('id',$u->id)->update(['attendance_resume_pending'=>true]);return;}
        foreach($versions as $s) {
            $today=self::today($s->timezone);$skip=AttendanceMath::date($today,-1);
            $shift=self::shiftFor($s,$today);
            if($shift&&AttendanceMath::ended($shift,self::now()))$skip=$today;
            if($skip>=$s->effective_date&&(!$s->reconciled_through||$s->reconciled_through<$skip)) DB::table('crm_shift_schedules')->where('id',$s->id)->update(['reconciled_through'=>$skip]);
        }
        DB::table('users')->where('id',$u->id)->update(['attendance_resume_pending'=>false]);
    }
    public static function leave(int $id,string $date): ?object {
        return DB::table('crm_leave_requests')->where('user_id',$id)->where('status','approved')->where('start_date','<=',$date)->where('end_date','>=',$date)->orderBy('id')->get()->first(fn($leave)=>ApprovedLeaveDates::covers($leave,$date));
    }
    public static function record(array $shift,string $status,?int $leaveId=null,?string $in=null): object {
        $id=DB::table('crm_attendances')->insertGetId($shift+WorkforcePolicy::snapshot()+['status'=>$status,'leave_request_id'=>$leaveId,'clock_in'=>$in,'created_at'=>self::stamp(),'updated_at'=>self::stamp(),
            'deducted_break_minutes'=>0,
            'late_minutes'=>$in?AttendanceMath::lateMinutes((object)$shift,AttendanceMath::instant($in),(int)WorkforcePolicy::get('late_grace_minutes')):0]);
        return DB::table('crm_attendances')->where('id',$id)->first();
    }
    public static function reconcile(User $employee): int {
        return DB::transaction(function()use($employee){
            $u=User::lockForUpdate()->findOrFail($employee->id); if($u->role!=='employee')return 0;
            self::expireOpenLocked($u);
            if($u->status!=='active'||$u->deleted_at)return 0;
            if($u->attendance_resume_pending){self::resume($u);$u->refresh();if($u->attendance_resume_pending)return 0;}
            $versions=self::schedules($u->id); if($versions->isEmpty())return 0; $now=self::now(); $created=0; $budget=366;
            foreach($versions as $i=>$s) {
                $date=max($s->effective_date,$s->reconciled_through?AttendanceMath::date($s->reconciled_through,1):$s->effective_date);
                $limit=self::today($s->timezone,$now);
                if(isset($versions[$i+1]))$limit=min($limit,AttendanceMath::date($versions[$i+1]->effective_date,-1));
                $through=null;
                if($date>$limit||$budget<=0)continue;
                // Load at most the remaining 366-day budget per effective version, under the employee lock.
                $bound=min($limit,AttendanceMath::date($date,$budget-1));
                $batch=$bound>AttendanceMath::date($date,2);
                $holidays=$batch?array_fill_keys(DB::table('crm_workforce_holidays')->whereBetween('work_date',[$date,$bound])->pluck('work_date')->all(),true):[];
                $records=$batch?array_fill_keys(DB::table('crm_attendances')->where('user_id',$u->id)->whereBetween('work_date',[$date,$bound])->pluck('work_date')->all(),true):[];
                $leaves=$batch?DB::table('crm_leave_requests')->where('user_id',$u->id)->where('status','approved')->where('start_date','<=',$bound)->where('end_date','>=',$date)->get():collect();
                $locked=$batch?array_fill_keys(DB::table('crm_workforce_month_locks')->where('user_id',$u->id)->whereBetween('month_start',[substr($date,0,7).'-01',substr($bound,0,7).'-01'])->pluck('month_start')->all(),true):[];
                while($date<=$limit&&$budget>0){
                    $shift=self::shiftFor($s,$date);
                    if($shift&&!($batch?isset($holidays[$date]):WorkforcePolicy::holiday($date))){
                        $row=$batch?isset($records[$date]):DB::table('crm_attendances')->where('user_id',$u->id)->where('work_date',$date)->exists();
                        $matching=$leaves->filter(fn($l)=>ApprovedLeaveDates::covers($l,$date));
                        // Existing validation prevents overlapping approved leaves; preserve legacy selection if corrupt data exists.
                        $leave=!$batch||$matching->count()>1?self::leave($u->id,$date):$matching->first();
                        $ended=AttendanceMath::ended($shift,$now);
                        if(!$row&&($leave||$ended)&&!($batch?isset($locked[substr($date,0,7).'-01']):DB::table('crm_workforce_month_locks')->where('user_id',$u->id)->where('month_start',substr($date,0,7).'-01')->exists())){self::record($shift,$leave?'approved_leave':'absent',$leave?->id);$created++;}
                        if(!$ended)break;
                    }
                    $through=$date; $date=AttendanceMath::date($date,1); $budget--;
                }
                if($through)DB::table('crm_shift_schedules')->where('id',$s->id)->update(['reconciled_through'=>$through]);
                if(!$budget)break;
            }
            return $created;
        },3);
    }
    // Caller holds the employee lock. Do not alter legacy break evidence past the cutoff.
    public static function cutoff(object $row):DateTimeImmutable {
        $end=AttendanceMath::instant($row->shift_end);
        return self::cutoffFromCandidates($row,self::candidates((int)$row->user_id,$end),fn($date)=>WorkforcePolicy::holiday($date));
    }
    /** Shared rule: projected reads and authoritative writes use identical cutoff arithmetic. */
    public static function cutoffFromCandidates(object $row,array $candidates,callable $holiday):DateTimeImmutable {
        $end=AttendanceMath::instant($row->shift_end);$cutoff=$end->modify('+'.WorkforcePolicy::value($row,'max_overtime_minutes').' minutes');
        foreach($candidates as $next){$start=AttendanceMath::instant($next['shift_start']);if($start>=$end&&$start->modify('-15 minutes')<$cutoff&&!$holiday($next['work_date'])){$cutoff=max($end,$start->modify('-15 minutes'));break;}}
        return $cutoff;
    }
    /** Read-only page projection. No process/global cache; no reuse for attendance writes. */
    public static function projectedCutoffs(iterable $rows):array {
        $eligible=[];
        foreach($rows as $row)if($row->clock_in)$eligible[(int)$row->id]=$row;
        if(!$eligible)return [];
        $ids=array_values(array_unique(array_map(fn($row)=>(int)$row->user_id,$eligible)));
        $versions=DB::table('crm_shift_schedules')->whereIn('user_id',$ids)->orderBy('effective_date')->get()->groupBy('user_id');
        $candidates=[];$dates=[];
        foreach($eligible as $id=>$row){
            $candidates[$id]=self::candidatesFromVersions($versions->get($row->user_id,[]),AttendanceMath::instant($row->shift_end));
            foreach($candidates[$id] as $shift)$dates[$shift['work_date']]=true;
        }
        $holidays=$dates?array_fill_keys(DB::table('crm_workforce_holidays')->whereIn('work_date',array_keys($dates))->pluck('work_date')->all(),true):[];
        $result=[];
        foreach($eligible as $id=>$row)$result[$id]=self::cutoffFromCandidates($row,$candidates[$id],fn($date)=>isset($holidays[$date]));
        return $result;
    }
    public static function expireOpenLocked(User $u,?int $actor=null,bool $accountClosing=false):int {
        $row=self::open($u->id);if(!$row||$row->needs_review||$row->close_reason==='account_clock_unavailable')return 0;
        $now=self::now();$cutoff=self::cutoff($row);
        if(!$accountClosing&&$now<$cutoff)return 0;
        $at=min($now,$cutoff);
        return self::finishLocked($row,$at,$accountClosing?'account_closed':'auto_checkout',$actor??$u->id)?1:0;
    }
    private static function finishLocked(object $row,DateTimeImmutable $at,string $reason,int $actor):bool {
        $stamp=AttendanceMath::utc($at);
        $breaks=DB::table('crm_attendance_breaks')->where('attendance_id',$row->id)->orderBy('id')->get();
        if(!$row->clock_in||$row->clock_in>$stamp||$breaks->contains(fn($b)=>$b->started_at>$stamp||($b->ended_at&&$b->ended_at>$stamp))){
            if(!$row->needs_review){DB::table('crm_attendances')->where('id',$row->id)->update(['needs_review'=>true,'updated_at'=>self::stamp()]);self::log($actor,'attendance.checkout_needs_review',['attendance_id'=>$row->id,'reason'=>'Timestamp exceeds safe checkout cutoff']);}
            return false;
        }
        DB::table('crm_attendance_breaks')->where('attendance_id',$row->id)->whereNull('ended_at')->update(['ended_at'=>$stamp]);
        $totals=AttendanceMath::calculate($row,$at,$breaks);
        $totals['late_minutes']=max(0,$totals['late_minutes']-WorkforcePolicy::value($row,'late_grace_minutes'));
        $totals['overtime_minutes']=min($totals['overtime_minutes'],WorkforcePolicy::value($row,'max_overtime_minutes'));
        $worked=$totals['regular_minutes']+$totals['overtime_minutes'];
        DB::table('crm_attendances')->where('id',$row->id)->update($totals+['clock_out'=>$stamp,'status'=>$worked<WorkforcePolicy::value($row,'minimum_work_minutes')?'incomplete':'present','overtime_status'=>$totals['overtime_minutes']>0?'pending':'none','close_reason'=>$reason,'needs_review'=>$reason!=='manual','updated_at'=>self::stamp()]);
        self::log($actor,'attendance.'.$reason,['attendance_id'=>$row->id,'clock_out'=>$stamp,'totals'=>$totals]);if($reason!=='manual')WorkforcePolicy::notify($row->user_id,'Attendance '.$row->work_date.' was automatically closed; contact staff if a correction is needed.');return true;
    }
    public static function closeForAccount(User $u,int $actor):void {
        if($u->role!=='employee')return;
        try{self::reconcile($u);self::expireOpenLocked($u,$actor,true);}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){
            if($e->getStatusCode()!==503)throw $e;
            // Security revocation must not depend on an external clock. Flag the session, preserve evidence.
            DB::table('crm_attendances')->where('user_id',$u->id)->where('status','in_progress')->update(['needs_review'=>true,'close_reason'=>'account_clock_unavailable']);
        }
    }
    public static function open(int $id): ?object { return DB::table('crm_attendances')->where('user_id',$id)->where('status','in_progress')->orderBy('id')->first(); }
    // Only untouched, derived absence rows are eligible for recovery after a clock correction.
    private static function emptyAbsence($q,string $table='crm_attendances') {
        return $q->where($table.'.status','absent')->whereNull($table.'.clock_in')->whereNull($table.'.clock_out')
            ->whereNull($table.'.leave_request_id')->whereNull($table.'.overtime_reviewed_at')->whereNull($table.'.overtime_reviewed_by')
            ->where($table.'.overtime_status','none')->where($table.'.actual_break_minutes',0)->where($table.'.deducted_break_minutes',0)
            ->where($table.'.regular_minutes',0)->where($table.'.late_minutes',0)->where($table.'.overtime_minutes',0)->where($table.'.approved_overtime_minutes',0)
            ->whereNotExists(fn($b)=>$b->selectRaw('1')->from('crm_attendance_breaks')->whereColumn('crm_attendance_breaks.attendance_id',$table.'.id'));
    }
    public static function excludePrematureAbsences($q,?DateTimeImmutable $now=null) {
        $stamp=AttendanceMath::utc($now??self::now());
        // Preserve the actual database row and ID. An absence must not appear before its shift ends.
        return $q->whereNot(fn($b)=>self::emptyAbsence($b,'a')->where('a.shift_end','>',$stamp));
    }
    private static function recoverableAbsence(array $shift,DateTimeImmutable $now): ?object {
        if(AttendanceMath::ended($shift,$now))return null;
        return self::emptyAbsence(DB::table('crm_attendances'))
            ->where('user_id',$shift['user_id'])->where('work_date',$shift['work_date'])->where('schedule_id',$shift['schedule_id'])
            ->where('timezone',$shift['timezone'])->where('shift_start',$shift['shift_start'])->where('shift_end',$shift['shift_end'])
            ->where('scheduled_minutes',$shift['scheduled_minutes'])->where('break_allowance_minutes',$shift['break_allowance_minutes'])->first();
    }
    public static function candidates(int $id,?DateTimeImmutable $now=null): array {
        return self::candidatesFromVersions(self::schedules($id),$now??self::now());
    }
    public static function candidatesFromVersions(iterable $versions,DateTimeImmutable $now):array {
        $versions=is_array($versions)?array_values($versions):iterator_to_array($versions,false);$items=[];
        foreach($versions as $i=>$s){
            $today=self::today($s->timezone,$now);
            if($s->effective_date>AttendanceMath::date($today,7)||isset($versions[$i+1])&&$versions[$i+1]->effective_date<=AttendanceMath::date($today,-1))continue;
            foreach(range(-1,7) as $offset){$date=AttendanceMath::date($today,$offset);
                if($date<$s->effective_date||isset($versions[$i+1])&&$date>=$versions[$i+1]->effective_date)continue;
                $shift=self::shiftFor($s,$date); if($shift)$items[]=$shift;
            }
        }
        usort($items,fn($a,$b)=>strcmp($a['shift_start'],$b['shift_start'])); return $items;
    }
    public static function available(int $id,?DateTimeImmutable $now=null,?iterable $versions=null): array {
        $now=$now??self::now(); $candidate=null; $next=null; $leave=null;
        $shifts=array_values(array_filter(self::candidatesFromVersions($versions??self::schedules($id),$now),fn($shift)=>!AttendanceMath::ended($shift,$now)));
        if(!$shifts)return ['available'=>null,'next'=>null,'leave_shift'=>null];
        $dates=array_values(array_unique(array_column($shifts,'work_date')));
        $holidays=DB::table('crm_workforce_holidays')->whereIn('work_date',$dates)->pluck('work_date')->flip();
        $records=DB::table('crm_attendances')->where('user_id',$id)->whereIn('work_date',$dates)->get()->keyBy('work_date');
        $leaves=DB::table('crm_leave_requests')->where('user_id',$id)->where('status','approved')->where('start_date','<=',max($dates))->where('end_date','>=',min($dates))->get();
        foreach($shifts as $shift){
            if($holidays->has($shift['work_date']))continue;
            $row=$records->get($shift['work_date']);
            if($row&&$row->status!=='approved_leave'){
                if(!self::recoverableAbsence($shift,$now))continue;
                $row=null; // A previously generated, premature absence is not a worked shift.
            }
            $l=$leaves->first(fn($leave)=>ApprovedLeaveDates::covers($leave,$shift['work_date']));
            if($l||$row){if(AttendanceMath::canCheckIn($shift,$now))$leave=$shift;continue;}
            if(AttendanceMath::canCheckIn($shift,$now)){$candidate=$shift;break;}
            if(!$next)$next=$shift;
        }
        return ['available'=>$candidate,'next'=>$next,'leave_shift'=>$leave];
    }
    public static function present(object $row,?iterable $breaks=null,?DateTimeImmutable $readCutoff=null,?DateTimeImmutable $readNow=null): array {
        $a=(array)$row;
        if($row->status==='in_progress'&&$row->clock_in){
            $a=array_replace($a,AttendanceMath::calculate($row,min($readNow??self::now(),$readCutoff??self::cutoff($row)),$breaks??DB::table('crm_attendance_breaks')->where('attendance_id',$row->id)->get(),true));
            $a['late_minutes']=max(0,$a['late_minutes']-WorkforcePolicy::value($row,'late_grace_minutes'));
        }
        $a['payable_minutes']=AttendanceMath::payableMinutes((int)$a['regular_minutes'],(int)$a['approved_overtime_minutes']);
        return $a;
    }
    public static function needsReconcile(User $u,$versions,DateTimeImmutable $now,?array $holidays=null,?array $approvedLeaves=null):bool {
        foreach($versions as $i=>$s){
            $date=max($s->effective_date,$s->reconciled_through?AttendanceMath::date($s->reconciled_through,1):$s->effective_date);
            $today=self::today($s->timezone,$now);$limit=isset($versions[$i+1])?min($today,AttendanceMath::date($versions[$i+1]->effective_date,-1)):$today;
            if($date>$limit)continue;if($date<$today)return true;
            $shift=self::shiftFor($s,$date);
            if(!$shift||($holidays===null?WorkforcePolicy::holiday($date):isset($holidays[$date]))||AttendanceMath::ended($shift,$now))return true;
            $leave=$approvedLeaves===null?self::leave($u->id,$date):collect($approvedLeaves)->contains(fn($l)=>ApprovedLeaveDates::covers($l,$date));
            if($leave&&!DB::table('crm_attendances')->where('user_id',$u->id)->where('work_date',$date)->exists())return true;
        }return false;
    }
    public static function state(User $u): array {
        $now=self::now();$versions=self::schedules($u->id);
        // Due-only recovery remains available even if the scheduler is down. Avoid repeat writes when not due.
        if($u->attendance_resume_pending||self::needsReconcile($u,$versions,$now)){
            self::reconcile($u);$versions=self::schedules($u->id);
        }
        $open=self::open($u->id);
        $projectCutoff=fn($row)=>self::cutoffFromCandidates($row,self::candidatesFromVersions($versions,AttendanceMath::instant($row->shift_end)),fn($date)=>WorkforcePolicy::holiday($date));
        $cutoff=$open?$projectCutoff($open):null;
        if($open&&$cutoff&&self::now()>=$cutoff&&!$open->needs_review){
            DB::transaction(function()use($u){$locked=User::lockForUpdate()->findOrFail($u->id);self::expireOpenLocked($locked);},3);
            $open=self::open($u->id);$versions=self::schedules($u->id);$cutoff=$open&&$open->clock_in?self::cutoffFromCandidates($open,self::candidatesFromVersions($versions,AttendanceMath::instant($open->shift_end)),fn($date)=>WorkforcePolicy::holiday($date)):null;
        }
        $latest=$versions->last();
        // One UTC instant for display and shift eligibility. Keep the legacy field for older clients.
        $now=self::now();
        $context=self::scheduleContext($versions,$now);
        $zone=$open?->timezone??$context['schedule_timezone'];
        $projection=null;$openData=null;$onBreak=false;
        if($open&&$open->clock_in){
            $breaks=DB::table('crm_attendance_breaks')->where('attendance_id',$open->id)->orderBy('id')->get(['started_at','ended_at']);
            $onBreak=$breaks->contains(fn($b)=>$b->ended_at===null);
            $openData=array_replace((array)$open,AttendanceMath::calculate($open,min($now,$cutoff),$breaks,true));
            $openData['late_minutes']=max(0,$openData['late_minutes']-WorkforcePolicy::value($open,'late_grace_minutes'));
            $openData['payable_minutes']=AttendanceMath::payableMinutes((int)$openData['regular_minutes'],(int)$openData['approved_overtime_minutes']);
            // Display-only projection. The server remains authoritative for every write.
            $projection=['attendance_id'=>(int)$open->id,'cutoff_ms'=>$cutoff->getTimestamp()*1000,
                'breaks'=>$breaks->map(fn($b)=>['started_at'=>$b->started_at,'ended_at'=>$b->ended_at])->values()->all()];
        }
        if($open&&!$openData){$openData=self::present($open);}
        return ['server_now'=>AttendanceMath::utc($now),'server_now_ms'=>$now->getTimestamp()*1000+(int)$now->format('v'),'clock_source'=>self::clockSource(),
            'timezone'=>$zone,'late_grace_minutes'=>(int)WorkforcePolicy::get('late_grace_minutes'),'schedule'=>$latest?self::serializeSchedule($latest):null,'open'=>$openData,
            'on_break'=>$onBreak,'timer'=>$projection]+$context+self::available($u->id,$now,$versions);
    }
    public static function serializeSchedule(object $s): array {return array_replace((array)$s,['days'=>json_decode($s->days,true)]);}
    public static function act(User $employee,string $action,?int $attendanceId=null,?string $requestId=null,?string $expectedWorkDate=null): array {
        self::now();
        $result=DB::transaction(function()use($employee,$action,$attendanceId,$requestId,$expectedWorkDate){
            $u=User::lockForUpdate()->findOrFail($employee->id);abort_unless($u->role==='employee'&&$u->status==='active'&&!$u->deleted_at,403);
            $fingerprint=hash('sha256',json_encode([$action,$attendanceId,$expectedWorkDate],JSON_THROW_ON_ERROR));
            if($requestId){
                $receipt=DB::table('crm_attendance_action_receipts')->where('user_id',$u->id)->where('request_id',$requestId)->first();
                if($receipt){abort_unless(hash_equals($receipt->fingerprint,$fingerprint),409,'This request ID belongs to another attendance action.');return true;}
            }
            $now=self::now();if($u->attendance_resume_pending)self::resume($u); $stamp=AttendanceMath::utc($now); $row=self::open($u->id);
            if($row&&($now>=self::cutoff($row)||$row->needs_review)) {abort_if($row->needs_review,409,'Attendance needs staff correction.');if($action==='check_in'){self::expireOpenLocked($u);$row=self::open($u->id);}elseif($action!=='check_out')abort(409,'Shift has ended; refresh or check out.');}
            if($action==='check_in'){
                abort_if($row,409,'You already have an open shift.');
                $shift=self::available($u->id,$now)['available'];abort_unless($shift,422,'Check-in is available only within your assigned shift window, beginning 15 minutes early.');
                abort_if($expectedWorkDate!==null&&$shift['work_date']!==$expectedWorkDate,409,'The available shift changed. Refresh before checking in.');
                WorkforcePolicy::assertUnlocked($u->id,$shift['work_date'],$shift['work_date']);
                $premature=self::recoverableAbsence($shift,$now);
                if($premature){
                    // Reuse the derived row instead of deleting attendance or inserting a duplicate work date.
                    DB::table('crm_attendances')->where('id',$premature->id)->update([
                        'status'=>'in_progress','clock_in'=>$stamp,'deducted_break_minutes'=>0,
                        'late_minutes'=>AttendanceMath::lateMinutes((object)$shift,$now,WorkforcePolicy::value($premature,'late_grace_minutes')),'updated_at'=>$stamp,
                    ]);
                    self::log($u->id,'attendance.premature_absence_recovered',['attendance_id'=>$premature->id,'work_date'=>$shift['work_date'],'original_created_at'=>$premature->created_at,'clock_in'=>$stamp]);
                }else self::record($shift,'in_progress',null,$stamp);
            }else{
                abort_unless($row&&(int)$row->id===$attendanceId,409,'This attendance session is no longer active. Refresh your page.');
                $break=DB::table('crm_attendance_breaks')->where('attendance_id',$row->id)->whereNull('ended_at')->first();
                // Never write a negative duration if an old session was created with an incorrect clock.
                $lastBreak=DB::table('crm_attendance_breaks')->where('attendance_id',$row->id)->max('ended_at');
                abort_if($stamp<$row->clock_in||($break&&$stamp<$break->started_at)||($lastBreak&&$stamp<$lastBreak),409,'This session contains a future timestamp from the old clock. Admin must review it before attendance can be changed.');
                if($action==='break_start'){
                    abort_if($break,409,'A break is already running.');abort_if($stamp<$row->shift_start,422,'Breaks are available after the shift starts.');
                    DB::table('crm_attendance_breaks')->insert(['attendance_id'=>$row->id,'started_at'=>$stamp]);
                }elseif($action==='break_end'){
                    abort_unless($break,409,'No break is running.');DB::table('crm_attendance_breaks')->where('id',$break->id)->update(['ended_at'=>$stamp]);
                }else{
                    $cutoff=self::cutoff($row);
                    if(!self::finishLocked($row,min($now,$cutoff),$now>=$cutoff?'auto_checkout':'manual',$u->id))return 'needs_review';
                }
            }
            if($requestId)DB::table('crm_attendance_action_receipts')->insert(['user_id'=>$u->id,'request_id'=>$requestId,'fingerprint'=>$fingerprint,'created_at'=>$stamp]);
            return false;
        },3);
        // Commit the review flag and audit first, but never save a successful receipt for a failed checkout.
        abort_if($result==='needs_review',409,'Checkout requires staff correction. Your attendance remains open.');
        $state=self::state($employee);
        if($requestId)$state['action_receipt']=['request_id'=>$requestId,'replayed'=>$result,'committed'=>true];
        return $state;
    }
    public static function log(int $actor,string $action,array $details): void {
        DB::table('activity_logs')->insert(['user_id'=>$actor,'action'=>$action,'details'=>json_encode($details),'created_at'=>self::stamp(),'updated_at'=>self::stamp()]);
    }
}
