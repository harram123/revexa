<?php
namespace App\Http\Controllers;

use App\Models\User;
use App\Services\{AttendanceMath,WorkforceAttendance as Work,WorkforcePolicy as Policy,DepartmentAccess,WorkspacePermissions};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class AttendanceController
{
    private function actor(Request $r): User {
        $u=$r->user(); abort_unless($u&&$u->status==='active'&&!$u->deleted_at&&in_array($u->role,['admin','hr','employee'],true),403);return $u;
    }
    private function staff(Request $r,string $permission): User {
        $u=$this->actor($r);abort_unless(in_array($u->role,['admin','hr'],true)&&$u->allowsWorkspace($permission),403);return $u;
    }
    private function employee(Request $r): User { $u=$this->actor($r);abort_unless($u->role==='employee',403);return $u; }
    private function target(User $p): void {abort_unless($p->role==='employee',404);}
    public function timezones(Request $r) {
        $u=$this->actor($r);
        abort_unless(in_array($u->role,['admin','hr'],true)&&($u->allowsWorkspace('shift.view')||$u->allowsWorkspace('shift.assign')),403);
        return response()->json(['zones'=>\App\Services\TimezoneCatalog::all()])->header('Cache-Control','private, no-store');
    }
    public function schedule(Request $r,User $person) {
        $u=$this->staff($r,'shift.view');$this->target($person);DepartmentAccess::check($u,$person);
        $versions=Work::schedules($person->id);
        $result=['schedules'=>$versions->map(fn($s)=>Work::serializeSchedule($s))->values(),'can_assign'=>$u->allowsWorkspace('shift.assign'),'can_reschedule_today'=>$u->allowsWorkspace('shift.assign')&&$u->allowsWorkspace('attendance.correct')];
        try{
            $now=Work::now();$preview=Work::immediateAssignmentPreview($versions,$now);
            $row=DB::table('crm_attendances')->where('user_id',$person->id)->where('work_date',$preview['date'])->first();
            $preview['requires_reason']=($preview['old_shift_ended']&&!Policy::holiday($preview['date']))||$row!==null;
            $result+=Work::scheduleContext($versions,$now)+['server_now_ms'=>$now->getTimestamp()*1000,'immediate_preview'=>$preview];
        }
        catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){if($e->getStatusCode()!==503)throw $e;$result['clock_unavailable']=true;}
        return response()->json($result)->header('Cache-Control','no-store, private');
    }
    public function assign(Request $r,User $person) {
        $u=$this->staff($r,'shift.assign');$this->target($person);DepartmentAccess::check($u,$person);return Work::serializeSchedule(Work::assign($person,$u,$r->all()));
    }
    public function state(Request $r) {
        $u=$this->employee($r);$d=$r->validate(['request_id'=>'nullable|uuid']);$state=Work::state($u);
        if(!empty($d['request_id'])){
            $id=strtolower($d['request_id']);$state['action_receipt']=['request_id'=>$id,'committed'=>DB::table('crm_attendance_action_receipts')->where('user_id',$u->id)->where('request_id',$id)->exists()];
        }
        return response()->json($state)->header('Cache-Control','no-store, private');
    }
    public function action(Request $r) {
        $u=$this->employee($r);$d=$r->validate(['action'=>['required',Rule::in(['check_in','check_out','break_start','break_end'])],'attendance_id'=>'nullable|required_unless:action,check_in|integer|min:1','request_id'=>'nullable|uuid','expected_work_date'=>'nullable|date_format:Y-m-d']);
        return response()->json(Work::act($u,$d['action'],isset($d['attendance_id'])?(int)$d['attendance_id']:null,isset($d['request_id'])?strtolower($d['request_id']):null,$d['expected_work_date']??null))->header('Cache-Control','no-store, private');
    }
    private function scope(Request $r,string $table,string $permission) {
        $u=$this->actor($r);$d=$r->validate(['employee_id'=>'nullable|integer|min:1','q'=>'nullable|string|max:100','page'=>'nullable|integer|min:1|max:100000']);
        $q=DB::table($table.' as a')->join('users as u','u.id','=','a.user_id')->where('u.role','employee')->select('a.*','u.name as employee_name','u.email as employee_email');
        if($u->role==='employee')$q->where('a.user_id',$u->id);else{
            $this->staff($r,$permission);DepartmentAccess::restrict($q,$u,'u.department');
            if(!empty($d['employee_id']))$q->where('a.user_id',$d['employee_id']);
            if(!empty($d['q'])){$like='%'.str_replace(['!','%','_'],['!!','!%','!_'],$d['q']).'%';$q->where(fn($b)=>$b->whereRaw("u.name LIKE ? ESCAPE '!'",[$like])->orWhereRaw("u.email LIKE ? ESCAPE '!'",[$like]));}
        }
        return $q;
    }
    private function recordsQuery(Request $r) {
        $permission=$r->filled('overtime')?'overtime.view':'attendance.view';
        $q=$this->scope($r,'crm_attendances',$permission);
        try{$readNow=Work::now();$q=Work::excludePrematureAbsences($q,$readNow);$r->attributes->set('crm.attendance.read_now',$readNow);}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){if($e->getStatusCode()!==503||$r->is('api/workforce/attendance/export'))throw $e;$r->attributes->set('crm.attendance.clock_unverified',true);}
        $d=$r->validate(['from'=>'nullable|date_format:Y-m-d','to'=>'nullable|date_format:Y-m-d|after_or_equal:from','status'=>['nullable',Rule::in(['present','absent','approved_leave','in_progress','incomplete'])],'overtime'=>['nullable',Rule::in(['all','pending','approved','rejected','none'])]]);
        if(!empty($d['from']))$q->where('a.work_date','>=',$d['from']);if(!empty($d['to']))$q->where('a.work_date','<=',$d['to']);
        if(!empty($d['status']))$q->where('a.status',$d['status']);
        if(!empty($d['overtime'])){
            $q->whereIn('a.status',['present','incomplete'])->whereNotNull('a.clock_out');
            if($d['overtime']==='all')$q->where('a.overtime_status','!=','none');
            else $q->where('a.overtime_status',$d['overtime']);
        }
        return $q->orderByDesc('a.work_date')->orderByDesc('a.id');
    }
    public function records(Request $r) {
        $page=\App\Services\ProjectedWorkforcePage::paginate($this->recordsQuery($r),$r,'crm_attendances');$open=$page->getCollection()->where('status','in_progress')->pluck('id');
        $breaks=DB::table('crm_attendance_breaks')->whereIn('attendance_id',$open)->get()->groupBy('attendance_id');
        if($r->attributes->get('crm.attendance.clock_unverified'))return $page->through(fn($row)=>array_replace((array)$row,['clock_unverified'=>true,'payable_minutes'=>AttendanceMath::payableMinutes((int)$row->regular_minutes,(int)$row->approved_overtime_minutes)]));
        $openRows=$page->getCollection()->where('status','in_progress')->filter(fn($row)=>$row->clock_in);
        $readNow=$r->attributes->get('crm.attendance.read_now');
        $cutoffs=Work::projectedCutoffs($openRows);
        return $page->through(fn($row)=>Work::present($row,$breaks->get($row->id,[]),$cutoffs[(int)$row->id]??null,$readNow));
    }
    public function export(Request $r) {
        $this->staff($r,'attendance.export');$r->validate(['from'=>'required|date_format:Y-m-d','to'=>'required|date_format:Y-m-d|after_or_equal:from']);
        abort_if(AttendanceMath::instant($r->from)->diff(AttendanceMath::instant($r->to))->days>366,422,'Export at most 367 days at a time.');
        $q=$this->recordsQuery($r)->where('a.status','!=','in_progress');
        abort_if(DB::query()->fromSub((clone $q)->reorder()->select('a.id')->limit(20001),'crm_export_limit')->count()>20000,422,'Narrow the export to 20,000 records or fewer.');
        return response()->streamDownload(function()use($q){$out=fopen('php://output','w');$cols=['employee_name','employee_email','work_date','timezone','status','shift_start','shift_end','clock_in','clock_out','scheduled_minutes','actual_break_minutes','regular_minutes','late_minutes','overtime_minutes','approved_overtime_minutes','payable_minutes','close_reason'];fputcsv($out,$cols,',','"','');
            foreach($q->cursor() as $row){$data=Work::present($row);fputcsv($out,array_map(function($key)use($data){$v=$data[$key]??'';return is_string($v)&&preg_match('/^[=+@\-\t\r\n]/',$v)?"'".$v:$v;},$cols),',','"','');}fclose($out);},'attendance.csv',['Content-Type'=>'text/csv; charset=UTF-8','Cache-Control'=>'no-store, private']);

    }
    public function leaves(Request $r) {
        $q=$this->scope($r,'crm_leave_requests','leave.view');$d=$r->validate(['status'=>['nullable',Rule::in(['pending','approved','rejected','cancelled'])]]);
        if(!empty($d['status']))$q->where('a.status',$d['status']);return \App\Services\ProjectedWorkforcePage::paginate($q->orderByDesc('a.id'),$r,'crm_leave_requests');
    }
    public function requestLeave(Request $r) {
        $u=$this->employee($r);$d=$r->validate(['start_date'=>'required|date_format:Y-m-d','end_date'=>'required|date_format:Y-m-d|after_or_equal:start_date','type'=>['required',Rule::in(['annual','sick','personal','unpaid','other'])],'reason'=>'required|string|max:2000']);
        abort_if(AttendanceMath::minutes(AttendanceMath::instant($d['start_date']),AttendanceMath::instant($d['end_date']))>365*1440,422,'A leave request may cover at most 366 calendar days.');
        $id=DB::transaction(function()use($u,$d){
            $locked=User::lockForUpdate()->findOrFail($u->id);abort_unless($locked->role==='employee'&&$locked->status==='active'&&!$locked->deleted_at,403);
            $versions=Work::schedules($u->id);$today=Work::scheduleContext($versions,Work::now())['schedule_local_date'];
            abort_if($d['start_date']<AttendanceMath::date($today,-(int)Policy::get('retroactive_leave_days')),422,'Leave starts before the allowed retrospective request window.');
            Policy::assertUnlocked($u->id,$d['start_date'],$d['end_date']);
            abort_unless(Policy::workingDays($versions,$d['start_date'],$d['end_date'])>0,422,'Your request must include at least one assigned non-holiday working day.');
            abort_if(DB::table('crm_leave_requests')->where('user_id',$u->id)->whereIn('status',['pending','approved'])->where('start_date','<=',$d['end_date'])->where('end_date','>=',$d['start_date'])->exists(),409,'A pending or approved request already overlaps these dates.');
            abort_if(DB::table('crm_attendances')->where('user_id',$u->id)->whereBetween('work_date',[$d['start_date'],$d['end_date']])->whereNotNull('clock_in')->exists(),409,'Attendance already exists on a requested date.');
            return DB::table('crm_leave_requests')->insertGetId($d+['user_id'=>$u->id,'status'=>'pending','created_at'=>Work::stamp(),'updated_at'=>Work::stamp()]);
        },3);
        return response()->json(DB::table('crm_leave_requests')->where('id',$id)->first(),201);
    }
    public function reviewLeave(Request $r,int $id) {
        $u=$this->staff($r,'leave.approve');$d=$r->validate(['decision'=>['required',Rule::in(['approved','rejected'])],'note'=>'nullable|string|max:2000']);
        $candidate=DB::table('crm_leave_requests')->where('id',$id)->first();abort_unless($candidate,404);
        DB::transaction(function()use($candidate,$u,$d){
            $u=WorkspacePermissions::lockedStaff($u,'leave.approve');
            $employee=User::lockForUpdate()->findOrFail($candidate->user_id);$this->target($employee);DepartmentAccess::check($u,$employee);
            $leave=DB::table('crm_leave_requests')->where('id',$candidate->id)->lockForUpdate()->first();abort_unless($leave->status==='pending',409,'This request has already been reviewed.');
            Policy::assertUnlocked($employee->id,$leave->start_date,$leave->end_date);
            if($d['decision']==='approved'){
                $limit=Policy::get('annual_leave_days');$versions=Work::schedules($employee->id);
                $approvedDates=Policy::workingDates($versions,$leave->start_date,$leave->end_date);
                abort_if(!$approvedDates,422,'No assigned non-holiday work dates remain in this request.');
                if($leave->type==='annual'&&$limit!==null){for($year=(int)substr($leave->start_date,0,4);$year<=(int)substr($leave->end_date,0,4);$year++){
                    $start=$year.'-01-01';$end=$year.'-12-31';$used=Policy::annualUsed($employee->id,$versions,$start,$end);$requested=Policy::workingDays($versions,max($start,$leave->start_date),min($end,$leave->end_date));abort_if($used+$requested>$limit,422,'Annual leave balance would be exceeded for '.$year.'.');}}
                $attendance=DB::table('crm_attendances')->where('user_id',$employee->id)->whereBetween('work_date',[$leave->start_date,$leave->end_date]);
                abort_if((clone $attendance)->whereNotNull('clock_in')->exists(),409,'An employee checked in on a requested date. Reject the request or ask for corrected dates.');
                abort_if(DB::table('crm_leave_requests')->where('user_id',$employee->id)->where('status','approved')->where('start_date','<=',$leave->end_date)->where('end_date','>=',$leave->start_date)->exists(),409,'Approved leave already overlaps these dates.');
                (clone $attendance)->whereIn('work_date',$approvedDates)->where('status','absent')->update(['status'=>'approved_leave','leave_request_id'=>$leave->id,'updated_at'=>Work::stamp()]);
            }
            DB::table('crm_leave_requests')->where('id',$leave->id)->update(['status'=>$d['decision'],'reviewed_by'=>$u->id,'reviewed_at'=>Work::stamp(),'review_note'=>$d['note']??null,'updated_at'=>Work::stamp()]+($d['decision']==='approved'?['approved_work_dates'=>json_encode($approvedDates,JSON_THROW_ON_ERROR)]:[]));
            Work::log($u->id,'attendance.leave_reviewed',['leave_id'=>$leave->id,'employee_id'=>$employee->id,'decision'=>$d['decision'],'note'=>$d['note']??null]);
            Policy::notify($employee->id,'Leave '.$leave->start_date.' to '.$leave->end_date.' was '.$d['decision'].'.');
            if($d['decision']==='approved')Work::reconcile($employee);
        },3);return ['ok'=>true];
    }
    public function cancelLeave(Request $r,int $id) {
        $u=$this->employee($r);
        DB::transaction(function()use($u,$id){User::lockForUpdate()->findOrFail($u->id);$leave=DB::table('crm_leave_requests')->where('id',$id)->where('user_id',$u->id)->lockForUpdate()->first();abort_unless($leave,404);abort_unless($leave->status==='pending',409,'Only pending requests can be cancelled.');DB::table('crm_leave_requests')->where('id',$id)->update(['status'=>'cancelled','updated_at'=>Work::stamp()]);},3);
        return ['ok'=>true];
    }
    public function cancelApproved(Request $r,int $id) {
        $actor=$this->staff($r,'leave.approve');$d=$r->validate(['reason'=>'required|string|max:2000']);$candidate=DB::table('crm_leave_requests')->where('id',$id)->first();abort_unless($candidate,404);
        DB::transaction(function()use($actor,$d,$candidate){$actor=WorkspacePermissions::lockedStaff($actor,'leave.approve');$u=User::lockForUpdate()->findOrFail($candidate->user_id);DepartmentAccess::check($actor,$u);$row=DB::table('crm_leave_requests')->where('id',$candidate->id)->lockForUpdate()->first();abort_unless($row->status==='approved',409,'Only approved leave can be cancelled here.');
            Policy::assertUnlocked($u->id,$row->start_date,$row->end_date);$today=Work::scheduleContext(Work::schedules($u->id),Work::now())['schedule_local_date'];abort_unless($row->start_date>$today,409,'Only leave that has not started may be cancelled.');
            abort_if(DB::table('crm_attendances')->where('leave_request_id',$row->id)->exists(),409,'Attendance has already been generated; contact an administrator for an audited correction.');
            DB::table('crm_leave_requests')->where('id',$row->id)->update(['status'=>'cancelled','review_note'=>$d['reason'],'reviewed_at'=>Work::stamp(),'reviewed_by'=>$actor->id,'updated_at'=>Work::stamp()]);Work::log($actor->id,'attendance.approved_leave_cancelled',['leave_id'=>$row->id,'reason'=>$d['reason']]);Policy::notify($u->id,'Approved leave starting '.$row->start_date.' was cancelled by staff.');},3);return ['ok'=>true];
    }
    public function overtimeHistory(Request $r,int $id) {
        $actor=$this->staff($r,'overtime.approve');$row=DB::table('crm_attendances')->where('id',$id)->first();abort_unless($row,404);
        $employee=User::findOrFail($row->user_id);$this->target($employee);DepartmentAccess::check($actor,$employee);
        $items=DB::table('crm_attendance_corrections')->where('attendance_id',$id)->where('before','like','%"kind":"overtime_verification"%')->orderByDesc('id')->limit(25)->get();
        return ['data'=>$items->map(function($item){$before=json_decode($item->before,true);$after=json_decode($item->after,true);return ['id'=>$item->id,'actor_id'=>$item->actor_id,'reason'=>$item->reason,'created_at'=>$item->created_at,'previous_status'=>$before['record']['overtime_status']??null,'previous_approved_minutes'=>$before['record']['approved_overtime_minutes']??0,'actual_minutes'=>$after['overtime_minutes']??0,'proposed_minutes'=>$after['proposed_overtime_minutes']??0];})];
    }
    public function verifyOvertime(Request $r,int $id) {
        $actor=$this->staff($r,'overtime.approve');
        $d=$r->validate(['minutes'=>'required|integer|min:0|max:1440','reason'=>'required|string|min:5|max:2000','expected_actual_minutes'=>'required|integer|min:0','expected_token'=>'present|nullable|string|max:36','expected_status'=>['required',Rule::in(['none','pending','approved','rejected'])]]);
        $reason=trim($d['reason']);abort_if(mb_strlen($reason)<5,422,'Enter a verification reason of at least 5 characters.');
        $candidate=DB::table('crm_attendances')->where('id',$id)->first();abort_unless($candidate,404);
        return DB::transaction(function()use($candidate,$actor,$d,$reason){
            $actor=WorkspacePermissions::lockedStaff($actor,'overtime.approve');
            $employee=User::lockForUpdate()->findOrFail($candidate->user_id);$this->target($employee);DepartmentAccess::check($actor,$employee);
            $row=DB::table('crm_attendances')->where('id',$candidate->id)->lockForUpdate()->first();
            abort_unless($row&&in_array($row->status,['present','incomplete'],true)&&$row->clock_out,409,'Only completed shifts can be verified.');
            Policy::assertUnlocked($employee->id,$row->work_date,$row->work_date);
            abort_if(in_array($row->overtime_status,['approved','rejected'],true)&&$actor->role!=='admin',403,'Only an administrator can reopen finalized overtime.');
            abort_if((int)$row->overtime_minutes!==(int)$d['expected_actual_minutes']||$row->overtime_verification_token!==($d['expected_token']??null)||$row->overtime_status!==$d['expected_status'],409,'Overtime changed. Refresh and review the latest record.');
            $stamp=Work::stamp();$token=(string)\Illuminate\Support\Str::uuid();
            $values=['proposed_overtime_minutes'=>(int)$d['minutes'],'overtime_verified_by'=>$actor->id,'overtime_verified_at'=>$stamp,'overtime_verification_reason'=>$reason,'overtime_verification_token'=>$token,'approved_overtime_minutes'=>0,'overtime_status'=>'pending','overtime_reviewed_by'=>null,'overtime_reviewed_at'=>null,'overtime_note'=>null,'updated_at'=>$stamp];
            DB::table('crm_attendances')->where('id',$row->id)->update($values);
            DB::table('crm_attendance_corrections')->insert(['attendance_id'=>$row->id,'actor_id'=>$actor->id,'reason'=>$reason,'before'=>json_encode(['record'=>$row,'kind'=>'overtime_verification'],JSON_THROW_ON_ERROR),'after'=>json_encode(array_replace((array)$row,$values),JSON_THROW_ON_ERROR),'created_at'=>$stamp,'updated_at'=>$stamp]);
            Work::log($actor->id,'attendance.overtime_verified',['attendance_id'=>$row->id,'actual_minutes'=>$row->overtime_minutes,'proposed_minutes'=>(int)$d['minutes'],'previous_approved_minutes'=>$row->approved_overtime_minutes,'reason'=>$reason]);
            Policy::notify($employee->id,'Overtime for '.$row->work_date.' was verified and is pending approval.');
            return ['ok'=>true,'attendance'=>Work::present((object)array_replace((array)$row,$values))];
        },3);
    }
    public function reviewOvertime(Request $r,int $id) {
        $u=$this->staff($r,'overtime.approve');$d=$r->validate(['decision'=>['required',Rule::in(['approved','rejected'])],'minutes'=>'required_if:decision,approved|nullable|integer|min:0|max:1440','note'=>'nullable|string|max:2000','expected_actual_minutes'=>'nullable|integer|min:0','expected_token'=>'nullable|string|max:36']);
        $candidate=DB::table('crm_attendances')->where('id',$id)->first();abort_unless($candidate,404);
        DB::transaction(function()use($candidate,$u,$d){
            $u=WorkspacePermissions::lockedStaff($u,'overtime.approve');
            $employee=User::lockForUpdate()->findOrFail($candidate->user_id);$this->target($employee);DepartmentAccess::check($u,$employee);
            $row=DB::table('crm_attendances')->where('id',$candidate->id)->lockForUpdate()->first();abort_unless(in_array($row->status,['present','incomplete'],true)&&$row->clock_out,409,'Only completed shifts can be reviewed.');
            Policy::assertUnlocked($employee->id,$row->work_date,$row->work_date);
            abort_unless($row->overtime_status==='pending',409,'Overtime is already finalized or has no pending amount. An authorized correction is required.');
            // Overtime is a payable decision, not a correction of attendance evidence.
            // Keep any attendance review flag and original clock/break values intact.
            abort_if(isset($d['expected_actual_minutes'])&&(int)$d['expected_actual_minutes']!==(int)$row->overtime_minutes,409,'Calculated overtime changed. Close this popup, refresh and review the latest amount.');
            $minutes=$d['decision']==='approved'?(int)$d['minutes']:0;
            abort_if($row->overtime_verification_token!==($d['expected_token']??null),409,'Verification changed. Refresh before making a decision.');
            // Unadjusted pending records can still be approved directly; any different amount must be verified first.
            $proposal=$row->proposed_overtime_minutes===null?(int)$row->overtime_minutes:(int)$row->proposed_overtime_minutes;
            abort_if($d['decision']==='approved'&&$minutes!==$proposal,422,'Save a separate audited overtime verification before approving a different amount.');
            $override=$minutes>Policy::allowedOvertime($row);
            $note=trim((string)($d['note']??''));if($note===''&&$row->overtime_verification_token)$note=(string)$row->overtime_verification_reason;
            abort_if(($override||$row->needs_review)&&mb_strlen($note)<5,422,'Enter a review reason of at least 5 characters for a flagged shift or overtime above the calculated or configured amount.');
            DB::table('crm_attendances')->where('id',$row->id)->update(['overtime_status'=>$d['decision'],'approved_overtime_minutes'=>$minutes,'overtime_reviewed_by'=>$u->id,'overtime_reviewed_at'=>Work::stamp(),'overtime_note'=>$note!==''?$note:null,'updated_at'=>Work::stamp()]);
            Policy::notify($employee->id,'Overtime for '.$row->work_date.' was '.$d['decision'].' ('.AttendanceMath::durationLabel($minutes).' approved).');
            Work::log($u->id,'attendance.overtime_reviewed',['attendance_id'=>$row->id,'employee_id'=>$employee->id,'actual_minutes'=>$row->overtime_minutes,'previous_minutes'=>$row->approved_overtime_minutes,'approved_minutes'=>$minutes,'decision'=>$d['decision'],'note'=>$note!==''?$note:null,'override'=>$override,'attendance_needs_review'=>(bool)$row->needs_review,'configured_limit_minutes'=>Policy::value($row,'max_overtime_minutes')]);
        },3);return ['ok'=>true];
    }
}
