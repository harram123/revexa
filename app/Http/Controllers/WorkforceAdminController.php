<?php
namespace App\Http\Controllers;

use App\Models\User;
use App\Services\{AttendanceMath as Math,WorkforceAttendance as Work,WorkforcePolicy as Policy,DepartmentAccess,WorkspacePermissions,ApprovedLeaveDates};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

final class WorkforceAdminController {
    private function staff(Request $r,string $permission):User {
        $u=$r->user();abort_unless($u&&$u->status==='active'&&!$u->deleted_at&&in_array($u->role,['admin','hr'],true)&&$u->allowsWorkspace($permission),403);return $u;
    }
    private function admin(Request $r):User {$u=$this->staff($r,'attendance.view');abort_unless($u->role==='admin',403);return $u;}
    private function target(User $actor,int $id):User {$u=User::lockForUpdate()->findOrFail($id);abort_unless($u->role==='employee',404);DepartmentAccess::check($actor,$u);return $u;}
    public function settings(Request $r):array {
        $this->admin($r);return ['policy'=>Policy::all(),'holidays'=>DB::table('crm_workforce_holidays')->where('work_date','>=',now('UTC')->subYear()->toDateString())->orderBy('work_date')->limit(1000)->get()];
    }
    public function saveSettings(Request $r):array {
        $actor=$this->admin($r);$d=$r->validate(['max_overtime_minutes'=>'required|integer|min:0|max:1440','late_grace_minutes'=>'required|integer|min:0|max:120','minimum_work_minutes'=>'required|integer|min:1|max:1440','retroactive_leave_days'=>'required|integer|min:0|max:365','annual_leave_days'=>'present|nullable|integer|min:0|max:366']);
        DB::transaction(function()use($actor,$d){$before=Policy::all();foreach($d as $key=>$value)DB::table('crm_workforce_settings')->updateOrInsert(['key'=>$key],['value'=>json_encode($value===null?null:(int)$value),'updated_at'=>now(),'created_at'=>now()]);Work::log($actor->id,'attendance.policy_updated',['before'=>$before,'after'=>$d]);},3);
        $r->attributes->remove('crm.workforce.policy');return $this->settings($r);
    }
    private function futureHoliday(string $date):void {
        // A two-day UTC margin ensures no employee timezone has reached the date yet.
        abort_if($date<Math::date(Work::today('UTC'),2),422,'Holiday changes must be at least two UTC calendar days ahead. Existing attendance is never rewritten.');
        abort_if(DB::table('crm_attendances')->where('work_date',$date)->exists(),409,'Attendance already exists for this date.');
        // No silent changes to approved leave or annual entitlement.
        abort_if(DB::table('crm_leave_requests')->where('status','approved')->where('start_date','<=',$date)->where('end_date','>=',$date)->get()->contains(fn($leave)=>ApprovedLeaveDates::covers($leave,$date)),409,'An approved leave working date overlaps this holiday change. Resolve the leave first.');
    }
    public function holiday(Request $r):array {
        $actor=$this->admin($r);$d=$r->validate(['work_date'=>'required|date_format:Y-m-d','name'=>'required|string|max:150']);$this->futureHoliday($d['work_date']);
        DB::transaction(function()use($actor,$d){DB::table('crm_workforce_holidays')->updateOrInsert(['work_date'=>$d['work_date']],['name'=>$d['name'],'updated_at'=>now(),'created_at'=>now()]);Work::log($actor->id,'attendance.holiday_saved',$d);});return $this->settings($r);
    }
    public function removeHoliday(Request $r,string $date):array {
        $actor=$this->admin($r);validator(['date'=>$date],['date'=>'required|date_format:Y-m-d'])->validate();$this->futureHoliday($date);
        DB::transaction(function()use($actor,$date){DB::table('crm_workforce_holidays')->where('work_date',$date)->delete();Work::log($actor->id,'attendance.holiday_removed',['work_date'=>$date]);});return $this->settings($r);
    }
    public function balance(Request $r):array {
        $u=$r->user();abort_unless($u->role==='employee',403);$versions=Work::schedules($u->id);$today=Work::scheduleContext($versions,Work::now())['schedule_local_date'];[$start,$end]=Policy::yearBounds($today);
        $used=Policy::annualUsed($u->id,$versions,$start,$end);$limit=Policy::get('annual_leave_days');return ['year'=>substr($start,0,4),'annual_entitlement'=>$limit,'annual_used'=>$used,'annual_remaining'=>$limit===null?null:max(0,$limit-$used)];
    }
    public function notifications(Request $r):array {
        $u=$r->user();return ['data'=>DB::table('crm_workforce_notifications')->where('user_id',$u->id)->orderByDesc('id')->limit(30)->get(),'unread'=>DB::table('crm_workforce_notifications')->where('user_id',$u->id)->whereNull('read_at')->count()];
    }
    public function readNotifications(Request $r):array {
        $d=$r->validate(['through'=>'required|integer|min:1']);DB::table('crm_workforce_notifications')->where('user_id',$r->user()->id)->where('id','<=',$d['through'])->whereNull('read_at')->update(['read_at'=>now(),'updated_at'=>now()]);return ['ok'=>true];
    }
    public function live(Request $r):array {
        $actor=$this->staff($r,'attendance.view');
        $d=$r->validate(['page'=>'nullable|integer|min:1|max:100000','q'=>'nullable|string|max:100','stage'=>['nullable',Rule::in(['all','break','late','review','in_shift','shift_ended','offline'])]]);
        $q=DB::table('crm_attendances as a')->join('users as u','u.id','=','a.user_id')->where('a.status','in_progress')->where('u.role','employee');
        DepartmentAccess::restrict($q,$actor,'u.department');
        $breakExists='EXISTS (SELECT 1 FROM crm_attendance_breaks b WHERE b.attendance_id=a.id AND b.ended_at IS NULL)';
        $now=null;$today=null;
        try{$now=Work::now();}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){if($e->getStatusCode()!==503)throw $e;}
        $stamp=$now?Math::utc($now):null;
        $counts=(clone $q)->selectRaw('COUNT(*) AS total, COALESCE(SUM(CASE WHEN '.$breakExists.' THEN 1 ELSE 0 END),0) AS on_break, COALESCE(SUM(CASE WHEN a.late_minutes>0 THEN 1 ELSE 0 END),0) AS late, COALESCE(SUM(CASE WHEN a.needs_review THEN 1 ELSE 0 END),0) AS needs_review');
        if($stamp!==null)$counts->selectRaw('COALESCE(SUM(CASE WHEN a.shift_end > ? THEN 1 ELSE 0 END),0) AS in_shift, COALESCE(SUM(CASE WHEN a.shift_end <= ? THEN 1 ELSE 0 END),0) AS shift_ended',[$stamp,$stamp]);
        $counts=$counts->first();
        // Attendance presence is distinct from portal presence. Offline here means an
        // active employee without an open attendance, not a lost browser connection.
        $offline=DB::table('users as u')->where('u.role','employee')->where('u.status','active')->whereNull('u.deleted_at')
            ->whereNotExists(fn($b)=>$b->selectRaw('1')->from('crm_attendances as a')->whereColumn('a.user_id','u.id')->where('a.status','in_progress'));
        DepartmentAccess::restrict($offline,$actor,'u.department');
        $offlineCount=(clone $offline)->count();
        $stage=$d['stage']??'all';$filtered=$stage==='offline'?clone $offline:clone $q;
        $search=trim($d['q']??'');
        if($search!==''){$like='%'.str_replace(['!','%','_'],['!!','!%','!_'],$search).'%';$filtered->where(fn($b)=>$b->whereRaw("u.name LIKE ? ESCAPE '!'",[$like])->orWhereRaw("u.email LIKE ? ESCAPE '!'",[$like])->orWhereRaw("u.employee_code LIKE ? ESCAPE '!'",[$like]));}
        if($stage==='break')$filtered->whereRaw($breakExists);
        if($stage==='late')$filtered->where('a.late_minutes','>',0);
        if($stage==='review')$filtered->where('a.needs_review',true);
        // Do not classify a shift by an unverified browser or system clock.
        if(in_array($stage,['in_shift','shift_ended'],true)){
            abort_if($stamp===null,503,'Verified attendance time is unavailable. Select All open sessions to see saved records.');
            $filtered->where('a.shift_end',$stage==='in_shift'?'>':'<=',$stamp);
        }
        $canPhoto=$actor->role==='admin'||$actor->allowsWorkspace('people.view');
        // Match the existing portal-presence threshold; never use this clock for attendance math.
        $presenceSince=now('UTC')->subSeconds(90)->toDateTimeString();
        $peopleFields=['u.name','u.department','u.employee_code','u.status as account_status','u.profile_photo_path'];
        $presenceSql="CASE WHEN u.status='active' AND u.deleted_at IS NULL AND u.last_seen_at > ? THEN 1 ELSE 0 END AS portal_online";
        if($stage==='offline'){
            $rows=$filtered->select('u.id','u.id as user_id',...$peopleFields)->selectRaw($presenceSql,[$presenceSince])->orderBy('u.name')->orderBy('u.id')->paginate(25)->appends($r->only(['q','stage']));
            $rows->through(function($row)use($canPhoto){
                $result=(array)$row;unset($result['profile_photo_path']);$result['profile_photo_url']=$canPhoto?User::profilePhotoUrlFor((int)$row->user_id,$row->profile_photo_path):null;
                $result['has_open_session']=false;$result['timer']=null;return $result;
            });
        }else{
            $rows=$filtered->select('a.id','a.user_id','a.work_date','a.clock_in','a.shift_start','a.shift_end','a.timezone','a.needs_review','a.late_minutes','a.break_allowance_minutes','a.max_overtime_minutes',...$peopleFields)->selectRaw($presenceSql,[$presenceSince])->selectRaw('CASE WHEN '.$breakExists.' THEN 1 ELSE 0 END AS on_break')->orderByDesc('a.id')->paginate(25)->appends($r->only(['q','stage']));
            // Use exactly the existing adjacent-shift cutoff rule. Only the current page is projected.
            $breaks=DB::table('crm_attendance_breaks')->whereIn('attendance_id',$rows->getCollection()->pluck('id'))->orderBy('id')->get(['attendance_id','started_at','ended_at'])->groupBy('attendance_id');
            $cutoffs=$now?Work::projectedCutoffs($rows->getCollection()->filter(fn($row)=>!$row->needs_review)):[];
            $rows->through(function($row)use($now,$breaks,$canPhoto,$cutoffs){
                $result=(array)$row;unset($result['max_overtime_minutes'],$result['profile_photo_path']);$result['profile_photo_url']=$canPhoto?User::profilePhotoUrlFor((int)$row->user_id,$row->profile_photo_path):null;
                $result['has_open_session']=true;$result['timer']=null;
                if($now&&$row->clock_in&&!$row->needs_review){
                    $cutoff=$cutoffs[(int)$row->id];
                    $result['timer']=['attendance_id'=>(int)$row->id,'cutoff_ms'=>$cutoff->getTimestamp()*1000,'breaks'=>$breaks->get($row->id,collect())->map(fn($b)=>['started_at'=>$b->started_at,'ended_at'=>$b->ended_at])->values()->all()];
                }
                return $result;
            });
        }
        if($now){
            $utc=Work::today('UTC',$now);$today=['present'=>0,'absent'=>0,'approved_leave'=>0,'incomplete'=>0];
            $history=DB::table('crm_attendances as a')->join('users as u','u.id','=','a.user_id')->where('u.role','employee')->whereBetween('a.work_date',[Math::date($utc,-1),Math::date($utc,1)])->whereIn('a.status',array_keys($today));DepartmentAccess::restrict($history,$actor,'u.department');
            $history=Work::excludePrematureAbsences($history,$now);
            $groups=$history->select('a.timezone','a.work_date','a.status')->selectRaw('COUNT(*) AS total')->groupBy('a.timezone','a.work_date','a.status')->get();foreach($groups as $g)if($g->work_date===Work::today($g->timezone,$now))$today[$g->status]+=(int)$g->total;
        }
        // Read-only counters use the same role and department boundaries as the review pages.
        $approvals=[];
        if($actor->allowsWorkspace('leave.view')){
            $leave=DB::table('crm_leave_requests as a')->join('users as u','u.id','=','a.user_id')->where('u.role','employee')->where('a.status','pending');DepartmentAccess::restrict($leave,$actor,'u.department');$approvals['leave']=(int)$leave->count();
        }
        if($actor->allowsWorkspace('overtime.view')){
            $ot=DB::table('crm_attendances as a')->join('users as u','u.id','=','a.user_id')->where('u.role','employee')->whereIn('a.status',['present','incomplete'])->whereNotNull('a.clock_out')->where('a.overtime_status','pending');DepartmentAccess::restrict($ot,$actor,'u.department');$approvals['overtime']=(int)$ot->count();
        }
        return ['open'=>(int)$counts->total,'offline'=>(int)$offlineCount,'on_break'=>(int)$counts->on_break,'late'=>(int)$counts->late,'needs_review'=>(int)$counts->needs_review,'in_shift'=>$now?(int)$counts->in_shift:null,'shift_ended'=>$now?(int)$counts->shift_ended:null,'server_now_ms'=>$now?$now->getTimestamp()*1000:null,'today'=>$today,'approvals'=>$approvals,'rows'=>$rows];
    }
    private function correctionDateHint(iterable $versions, string $date, \DateTimeImmutable $checkIn): string
    {
        $matches = array_values(array_filter(
            Work::candidatesFromVersions($versions, $checkIn),
            fn ($shift) => $shift['work_date'] !== $date
                && Math::canCheckIn($shift, $checkIn)
                && !Policy::holiday($shift['work_date'])
        ));

        if (count($matches) !== 1) {
            return ' Enter the date the shift starts in the employee’s schedule timezone. Keep check-in and checkout in UTC.';
        }

        $match = $matches[0];
        return " The check-in matches the {$match['work_date']} shift in {$match['timezone']}. Verify that shift and use its date as Assigned Work Date.";
    }

    public function correctionContext(Request $r): array
    {
        $actor = $this->staff($r, 'attendance.correct');
        $data = $r->validate(['employee_id'=>'required|integer|min:1', 'work_date'=>'required|date_format:Y-m-d']);
        $employee = User::findOrFail($data['employee_id']);
        abort_unless($employee->role === 'employee', 404);
        DepartmentAccess::check($actor, $employee);
        $date = $data['work_date'];
        $row = DB::table('crm_attendances')->where('user_id', $employee->id)->where('work_date', $date)->first();
        $shift = $row ?? $this->manualShift($employee->id, $date, allowMissing: $actor->role === 'admin');
        if ($shift === null) {
            Policy::assertUnlocked($employee->id, $date, $date);
            abort_if(Work::leave($employee->id, $date), 409, 'Approved leave overlaps the requested date.');
            return ['employee_name'=>$employee->name, 'one_time_shift'=>true];
        }
        $shift = (object) $shift;
        return ['employee_name'=>$employee->name, 'timezone'=>$shift->timezone];
    }

    private function manualShift(int $employeeId, string $date, ?\DateTimeImmutable $utcCheckIn = null, bool $allowMissing = false): ?array
    {
        $versions = Work::schedules($employeeId);
        $schedule = $versions->last(fn ($version) => $version->effective_date <= $date);
        $shift = $schedule ? Work::shiftFor($schedule, $date) : null;
        abort_if(Policy::holiday($date), 422, "$date is a company holiday.");
        if ($shift === null && $allowMissing) {
            return null;
        }
        $issue = match (true) {
            $versions->isEmpty() => 'This employee has no assigned schedule.',
            $schedule === null => "$date is before this employee’s first schedule took effect ({$versions->first()->effective_date}).",
            $shift === null => "$date is a day off in the assigned schedule ({$schedule->timezone}).",
            default => null,
        };
        if ($issue !== null) {
            abort(422, $issue.($utcCheckIn ? $this->correctionDateHint($versions, $date, $utcCheckIn) : ' Select an assigned shift start date for this employee.'));
        }
        return $shift;
    }

    private function oneTimeShift(int $employeeId, string $date, array $details): array
    {
        $zone = $details['timezone'];
        $start = $this->correctionInstant($date.' '.$details['start'].':00', $zone, 'Shift start', null);
        abort_if($details['end'] === $details['start'], 422, 'Shift start and end must be different.');
        $endDate = $details['end'] < $details['start'] ? Math::date($date, 1) : $date;
        $end = $this->correctionInstant($endDate.' '.$details['end'].':00', $zone, 'Shift end', null);
        $minutes = Math::minutes($start, $end);
        $break = (int) $details['break_minutes'];
        abort_if($break >= $minutes, 422, 'Shift break allowance must be shorter than the shift.');
        foreach (Work::candidates($employeeId, $start) as $other) {
            if (Math::instant($other['shift_start']) < $end && Math::instant($other['shift_end']) > $start && !Policy::holiday($other['work_date'])) {
                abort(409, 'The one-time shift overlaps an assigned shift.');
            }
        }
        $overlap = DB::table('crm_attendances')->where('user_id', $employeeId)
            ->whereNotIn('status', ['absent','approved_leave'])
            ->where('shift_start', '<', Math::utc($end))->where('shift_end', '>', Math::utc($start))->exists();
        abort_if($overlap, 409, 'The one-time shift overlaps another attendance shift.');
        return [
            'user_id'=>$employeeId, 'schedule_id'=>null, 'work_date'=>$date, 'timezone'=>$zone,
            'shift_start'=>Math::utc($start), 'shift_end'=>Math::utc($end),
            'scheduled_minutes'=>$minutes, 'break_allowance_minutes'=>$break,
        ];
    }

    private function correctionInstant(string $value, string $timezone, string $field, ?string $existing): \DateTimeImmutable
    {
        $zone = new \DateTimeZone($timezone);
        $wall = Math::instant($value);
        $timestamp = $wall->getTimestamp();
        $matches = [];
        foreach ($zone->getTransitions($timestamp - 172800, $timestamp + 172800) ?: [['offset'=>$zone->getOffset($wall)]] as $transition) {
            $instant = $wall->setTimestamp($timestamp - $transition['offset']);
            if ($instant->setTimezone($zone)->format('Y-m-d H:i:s') === $value) {
                $matches[Math::utc($instant)] = $instant;
            }
        }
        if ($existing !== null && isset($matches[$existing])) {
            return $matches[$existing];
        }
        abort_if(!$matches, 422, "$field does not exist in $timezone due to a clock change. Check the recorded local time.");
        $hint = in_array($field, ['Check-in','Checkout'], true)
            ? ' Verify the UTC time and use the UTC input option.' : ' Enter an unambiguous shift boundary.';
        abort_if(count($matches) > 1, 422, "$field occurs twice in $timezone due to a clock change.".$hint);
        return reset($matches);
    }

    public function correction(Request $r):array {
        $actor=$this->staff($r,'attendance.correct');$d=$r->validate(['attendance_id'=>'nullable|integer|min:1','employee_id'=>'required_without:attendance_id|nullable|integer|min:1','work_date'=>'required_without:attendance_id|nullable|date_format:Y-m-d','clock_in'=>'required|date_format:Y-m-d H:i:s','clock_out'=>'required|date_format:Y-m-d H:i:s','input_timezone'=>'sometimes|required|string|max:64','break_minutes'=>'required|integer|min:0|max:2880','overtime_break_minutes'=>'nullable|integer|min:0|max:2880','reason'=>'required|string|min:5|max:2000']);
        $d += $r->validate([
            'one_time_shift'=>'sometimes|required|array:timezone,start,end,break_minutes',
            'one_time_shift.timezone'=>'required_with:one_time_shift|string|max:64|timezone',
            'one_time_shift.start'=>'required_with:one_time_shift|date_format:H:i',
            'one_time_shift.end'=>'required_with:one_time_shift|date_format:H:i',
            'one_time_shift.break_minutes'=>'required_with:one_time_shift|integer|min:0|max:1439',
        ]);
        $now=Work::now();
        return DB::transaction(function()use($actor,$d,$now){
            $actor=WorkspacePermissions::lockedStaff($actor,'attendance.correct');
            $candidate=isset($d['attendance_id'])?DB::table('crm_attendances')->where('id',$d['attendance_id'])->first():null;
            if(isset($d['attendance_id']))abort_unless($candidate,404);
            $u=$this->target($actor,(int)($candidate?->user_id??$d['employee_id']));$date=$candidate?->work_date??$d['work_date'];Policy::assertUnlocked($u->id,$date,$date);
            $row=DB::table('crm_attendances')->where('user_id',$u->id)->where('work_date',$date)->lockForUpdate()->first();
            $before=$row?(array)$row:null;
            $oneTime = $d['one_time_shift'] ?? null;
            if ($oneTime !== null) {
                abort_unless($actor->role === 'admin', 403, 'Only an administrator can add a one-time shift.');
                abort_if($row || $this->manualShift($u->id, $date, allowMissing: true), 409, 'Use the existing attendance record or assigned shift for this date.');
                abort_if(Work::leave($u->id, $date), 409, 'Approved leave overlaps the requested date.');
                $shift = (object) $this->oneTimeShift($u->id, $date, $oneTime);
            } else {
                $shift = $row ?? (object) $this->manualShift($u->id, $date, isset($d['input_timezone']) ? null : Math::instant($d['clock_in']));
            }
            if (isset($d['input_timezone'])) {
                abort_unless($d['input_timezone'] === $shift->timezone, 409, 'The assigned timezone changed. Reload the shift timezone and verify both times.');
                $in = $this->correctionInstant($d['clock_in'], $shift->timezone, 'Check-in', $row->clock_in ?? null);
                $out = $this->correctionInstant($d['clock_out'], $shift->timezone, 'Checkout', $row->clock_out ?? null);
            } else {
                $in = Math::instant($d['clock_in']);
                $out = Math::instant($d['clock_out']);
            }
            abort_if($out <= $in, 422, 'Checkout must be after check-in.');
            abort_if($out > $now, 422, 'Checkout cannot be in the future.');
            abort_if($row?->status==='approved_leave'||$row?->leave_request_id||Work::leave($u->id,$date),409,'Approved leave must be resolved first.');
            abort_if(in_array($row?->overtime_status,['approved','rejected'],true)&&$actor->role!=='admin',403,'Only an administrator can correct finalized overtime.');
            $other = DB::table('crm_attendances')->where('user_id',$u->id)
                ->when($row, fn ($query) => $query->where('id', '!=', $row->id))
                ->whereNotNull('clock_in')->where('clock_in','<',Math::utc($out))
                ->where(fn($q)=>$q->whereNull('clock_out')->orWhere('clock_out','>',Math::utc($in)))->exists();
            abort_if($other,409,'Corrected times overlap another attendance session.');
            $checkInOpens = Math::instant($shift->shift_start)->modify('-15 minutes');
            $shiftEnd = Math::instant($shift->shift_end);
            $displayTimezone = new \DateTimeZone($d['input_timezone'] ?? 'UTC');
            $formatTime = fn (\DateTimeImmutable $time) => $time->setTimezone($displayTimezone)->format('Y-m-d H:i:s T');
            if ($in < $checkInOpens || $in >= $shiftEnd) {
                $message = 'Check-in must be on or after '.$formatTime($checkInOpens).' and before '.$formatTime($shiftEnd).' for '.$date.' ('.$shift->timezone.').';
                if ($oneTime !== null) {
                    $message .= ' Verify AM/PM for the scheduled and actual times.';
                }
                if (!isset($d['attendance_id']) && !isset($d['input_timezone'])) {
                    $message .= $this->correctionDateHint(Work::schedules($u->id), $date, $in);
                }
                abort(422, $message);
            }
            $policyShift = $row ?? (object) ((array) $shift + Policy::snapshot());
            $checkoutCutoff = Work::cutoff($policyShift);
            abort_if($out > $checkoutCutoff, 422, 'Checkout must be at or before '.$formatTime($checkoutCutoff).' for the assigned shift.');
            [$regularGross,$otGross]=Math::grossMinutes($shift,$in,$out);$actual=(int)$d['break_minutes'];abort_if($actual>$regularGross+$otGross,422,'Break minutes exceed worked minutes.');
            $beforeBreaks=$row ? DB::table('crm_attendance_breaks')->where('attendance_id',$row->id)->orderBy('id')->get()->all() : [];
            [$recordedRegularBreak,$recordedOvertimeBreak]=Math::breakMinutes($shift,$in,$out,$beforeBreaks);
            if(isset($d['overtime_break_minutes']))$otBreak=(int)$d['overtime_break_minutes'];
            elseif($recordedRegularBreak+$recordedOvertimeBreak===$actual)$otBreak=$recordedOvertimeBreak;
            else $otBreak=max(0,$actual-$regularGross); // legacy callers: regular-first if no split was supplied.
            abort_if($otBreak>$actual||$otBreak>$otGross||$actual-$otBreak>$regularGross,422,'Break split exceeds the regular or overtime work window.');
            if ($oneTime !== null) {
                $scheduleColumn = collect(Schema::getColumns('crm_attendances'))->firstWhere('name', 'schedule_id');
                abort_unless($scheduleColumn['nullable'] ?? false, 409, 'One-time attendance database setup is incomplete. Apply the attendance migration and retry.');
            }
            $row ??= Work::record((array) $shift, 'absent');
            $totals=Math::allocate($row,$regularGross,$otGross,$actual-$otBreak,$otBreak);$deduct=$totals['deducted_break_minutes'];$regular=$totals['regular_minutes'];$ot=$totals['overtime_minutes'];
            // Close only a compatible open break; retain legacy incompatible evidence in correction history and original rows.
            DB::table('crm_attendance_breaks')->where('attendance_id',$row->id)->whereNull('ended_at')->where('started_at','<=',Math::utc($out))->update(['ended_at'=>Math::utc($out)]);
            $stamp=Work::stamp();$values=['clock_in'=>Math::utc($in),'clock_out'=>Math::utc($out),'actual_break_minutes'=>$actual,'deducted_break_minutes'=>$deduct,'regular_minutes'=>$regular,'late_minutes'=>Math::lateMinutes($row,$in,Policy::value($row,'late_grace_minutes')),'overtime_minutes'=>$ot,'status'=>$regular+$ot<Policy::value($row,'minimum_work_minutes')?'incomplete':'present','approved_overtime_minutes'=>0,'overtime_status'=>$ot>0?'pending':'none','overtime_reviewed_at'=>null,'overtime_reviewed_by'=>null,'overtime_note'=>null,'proposed_overtime_minutes'=>null,'overtime_verified_at'=>null,'overtime_verified_by'=>null,'overtime_verification_reason'=>null,'overtime_verification_token'=>null,'close_reason'=>'staff_correction','needs_review'=>false,'corrected_at'=>$stamp,'updated_at'=>$stamp];
            DB::table('crm_attendances')->where('id',$row->id)->update($values);$after=DB::table('crm_attendances')->where('id',$row->id)->first();
            DB::table('crm_attendance_corrections')->insert(['attendance_id'=>$row->id,'actor_id'=>$actor->id,'reason'=>$d['reason'],'before'=>json_encode(['record'=>$before,'breaks'=>$beforeBreaks],JSON_THROW_ON_ERROR),'after'=>json_encode($after,JSON_THROW_ON_ERROR),'created_at'=>$stamp,'updated_at'=>$stamp]);Work::log($actor->id,'attendance.corrected',['attendance_id'=>$row->id,'reason'=>$d['reason']]);Policy::notify($u->id,'Attendance for '.$date.' was corrected by staff.');return ['attendance'=>Work::present($after)];
        },3);
    }
    public function correctionHistory(Request $r,int $id):array {
        $actor=$this->staff($r,'attendance.correct');$row=DB::table('crm_attendances')->where('id',$id)->first();abort_unless($row,404);$u=User::findOrFail($row->user_id);DepartmentAccess::check($actor,$u);return ['data'=>DB::table('crm_attendance_corrections')->where('attendance_id',$id)->orderByDesc('id')->limit(25)->get()];
    }
    public function closeMonth(Request $r):array {
        $actor=$this->admin($r);$d=$r->validate(['employee_id'=>'required|integer|min:1','month'=>'required|date_format:Y-m','decision'=>['required',Rule::in(['close','reopen'])],'reason'=>'required|string|min:5|max:2000']);
        $start=$d['month'].'-01';$end=Math::instant($start)->modify('last day of this month')->format('Y-m-d');
        DB::transaction(function()use($actor,$d,$start,$end){$actor=WorkspacePermissions::lockedStaff($actor,'attendance.view');abort_unless($actor->role==='admin',403);$u=$this->target($actor,(int)$d['employee_id']);$q=DB::table('crm_workforce_month_locks')->where('user_id',$u->id)->where('month_start',$start);
            if($d['decision']==='close'){
                abort_if($q->exists(),409,'Month already closed.');$versions=Work::schedules($u->id);$today=Work::scheduleContext($versions,Work::now())['schedule_local_date'];abort_if($end>=$today,422,'Only completed months may be closed.');
                Work::reconcile($u);
                // Catch-up is bounded to 366 days; require the relevant schedule cursors to reach the month end.
                $versions=Work::schedules($u->id);foreach($versions as $i=>$s){$through=isset($versions[$i+1])?min($end,Math::date($versions[$i+1]->effective_date,-1)):$end;if($s->effective_date<=$through&&$through>=$start&&($s->reconciled_through??'')<$through&&$u->status==='active')abort(409,'Attendance catch-up is incomplete. Run reconciliation and try again.');}
                abort_if(DB::table('crm_attendances')->where('user_id',$u->id)->whereBetween('work_date',[$start,$end])->where(fn($b)=>$b->where('status','in_progress')->orWhere('overtime_status','pending')->orWhere('needs_review',true))->exists(),409,'Resolve open attendance, pending overtime and flagged records before closing.');
                abort_if(DB::table('crm_leave_requests')->where('user_id',$u->id)->where('status','pending')->where('start_date','<=',$end)->where('end_date','>=',$start)->exists(),409,'Resolve overlapping pending leave first.');
                DB::table('crm_workforce_month_locks')->insert(['user_id'=>$u->id,'month_start'=>$start,'locked_by'=>$actor->id,'reason'=>$d['reason'],'created_at'=>now(),'updated_at'=>now()]);
            }else{abort_unless($q->exists(),404,'Month is not closed.');$q->delete();}
            Work::log($actor->id,'attendance.month_'.$d['decision'],$d);Policy::notify($u->id,'Attendance month '.$d['month'].' was '.($d['decision']==='close'?'closed':'reopened').'.');
        },3);return ['ok'=>true];
    }
}
