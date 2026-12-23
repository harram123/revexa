// Always render integer-minute durations as hours plus remaining minutes.
export function duration(n){
  const value=Number(n);
  const m=Number.isFinite(value)?Math.max(0,Math.trunc(value)):0;
  return `${Math.floor(m/60)} hr ${m%60} min`;
}

// Same accounting rule as AttendanceMath::minuteIndex: ignore seconds at both endpoints.
// The real clock/authorization boundaries still use exact timestamps.
export function wholeMinutes(from,to){
  if(!Number.isFinite(from)||!Number.isFinite(to))return 0;
  return Math.max(0,Math.floor(to/60000)-Math.floor(from/60000));
}
const minuteProgress=(from,to,limit)=>Math.max(0,Math.min(1,wholeMinutes(from,to)/Math.max(1,wholeMinutes(from,limit))));
// Match the backend's whole-minute late calculation using UTC instants.
export function lateMinutes(start,now,grace=0){
  const from=start instanceof Date?start.getTime():Number(start);
  const to=now instanceof Date?now.getTime():Number(now);
  if(!Number.isFinite(from)||!Number.isFinite(to))return 0;
  const allowed=Number.isFinite(Number(grace))?Math.max(0,Math.trunc(Number(grace))):0;
  return Math.max(0,wholeMinutes(from,to)-allowed);
}

// Epoch milliseconds are timezone-independent; SQL UTC text is legacy compatibility only.
export function serverClockMilliseconds(state){
  if(Number.isSafeInteger(state?.server_now_ms)&&state.server_now_ms>0&&state.server_now_ms<=8640000000000000)return state.server_now_ms;
  const raw=state?.server_now;
  if(typeof raw!=='string'||!/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(raw))return null;
  const ms=Date.parse(raw.replace(' ','T')+'Z');
  return Number.isFinite(ms)?ms:null;
}
// Advance only by monotonic elapsed time, not browser wall-clock adjustments.
export function runningClockMilliseconds(anchor,received,tick){
  return anchor+Math.max(0,tick-received);
}
export function clockDisagreement(serverMs,browserMs){
  return Math.abs(browserMs-serverMs)>120000;
}
export function employeeClockLabels(ms,zone){
  const clock=new Date(ms);
  return {
    time:new Intl.DateTimeFormat('en-US',{timeZone:zone,hour:'numeric',minute:'2-digit',second:'2-digit',hour12:true}).format(clock),
    date:new Intl.DateTimeFormat('en-US',{timeZone:zone,weekday:'short',month:'short',day:'numeric',year:'numeric'}).format(clock),
  };
}

// Mirror the review endpoint's eligibility checks. SQL boolean values may be
// returned as false, 0 or '0'; a string zero must not hide the review action.
export function overtimeActionState(row,canReview){
  if(row?.overtime_status!=='pending')return 'finalized';
  const completed=['present','incomplete'].includes(row.status)&&Boolean(row.clock_out);
  if(!completed)return 'correction_required';
  return canReview?'review':'approval_required';
}

// A flag is informational on overtime; it still requires a separate attendance review.
export const attendanceNeedsReview=row=>![false,0,'0',null,undefined].includes(row?.needs_review);
export function overtimeReasonRequired(row,decision,approvedMinutes){
  return attendanceNeedsReview(row)||(decision==='approved'&&Number(approvedMinutes)>Math.min(Number(row.overtime_minutes)||0,Number(row.max_overtime_minutes??120)));
}
export function approvedOvertimeMinutes(hours,minutes){
  if(String(hours).trim()===''||String(minutes).trim()==='')return null;
  const h=Number(hours),m=Number(minutes),total=h*60+m;
  return Number.isInteger(h)&&Number.isInteger(m)&&h>=0&&m>=0&&m<=59&&total<=1440?total:null;
}

// Verification is a separate operation. A zero-overtime completed shift is eligible.
export function canVerifyOvertime(row,canReview,canReopen=false){
  return Boolean(canReview&&row?.clock_out&&['present','incomplete'].includes(row.status)&&
    (['none','pending'].includes(row.overtime_status)||(canReopen&&['approved','rejected'].includes(row.overtime_status))));
}

// Match AttendanceMath::minutes: difference of whole UTC minute boundaries.
const utcMs=value=>typeof value==='string'&&/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(value)?Date.parse(value.replace(' ','T')+'Z'):NaN;

// Do not guess from the browser clock or from an old API response without break evidence.
export function projectAttendance(open,timer,now){
  if(!open||!timer||String(open.id)!==String(timer.attendance_id)||!Number.isFinite(now)||!Number.isSafeInteger(timer.cutoff_ms)||!Array.isArray(timer.breaks))return null;
  const start=utcMs(open.shift_start),end=utcMs(open.shift_end),inAt=utcMs(open.clock_in);
  if(![start,end,inAt].every(Number.isFinite)||end<=start||timer.cutoff_ms<end||inAt>=end||now<inAt)return null;
  const at=Math.min(now,timer.cutoff_ms),workStart=Math.max(start,inAt);
  const regularGross=wholeMinutes(workStart,Math.min(at,end)),overtimeGross=wholeMinutes(Math.max(end,inAt),at);
  let regularBreak=0,overtimeBreak=0;
  for(const b of timer.breaks){
    const fromRaw=utcMs(b?.started_at),toRaw=b?.ended_at==null?at:utcMs(b.ended_at);
    if(!Number.isFinite(fromRaw)||!Number.isFinite(toRaw)||(b.ended_at!=null&&toRaw<fromRaw))return null;
    const from=Math.max(workStart,fromRaw),to=Math.min(at,toRaw);
    regularBreak+=wholeMinutes(from,Math.min(to,end));overtimeBreak+=wholeMinutes(Math.max(from,end),to);
  }
  const allowance=Math.max(0,Number(open.break_allowance_minutes)||0);
  const regularDeduct=Math.min(regularGross,Math.max(allowance,regularBreak)),overtimeDeduct=Math.min(overtimeGross,overtimeBreak);
  return {regular_minutes:regularGross-regularDeduct,live_regular_minutes:Math.max(0,regularGross-regularBreak),overtime_minutes:overtimeGross-overtimeDeduct,
    actual_break_minutes:regularBreak+overtimeBreak,deducted_break_minutes:regularDeduct+overtimeDeduct,
    session_minutes:wholeMinutes(inAt,at),clock_in_minutes:wholeMinutes(inAt,Math.min(at,end)),clock_in_progress:minuteProgress(inAt,Math.min(at,end),end),regular_progress:minuteProgress(workStart,Math.min(at,end),end),
    overtime_progress:minuteProgress(end,at,timer.cutoff_ms),
    overtime_capacity_minutes:wholeMinutes(end,timer.cutoff_ms),overtime_started:at>=end&&timer.cutoff_ms>end,cutoff_reached:now>=timer.cutoff_ms};
}

// Legacy overtime notices retain their database text; format only the known duration suffix.
export const workforceMessage=message=>String(message??'').replace(/(\b)(\d+) minutes approved(?=\))/g,(_,boundary,minutes)=>boundary+duration(minutes)+' approved');

// Live monitoring uses actual work; completed rows use finalized accounting values.
// Never relabel the older projected payable total as live work.
const knownMinutes=value=>{
  if(value==null||value===''||typeof value==='boolean')return null;
  const n=Number(value);return Number.isSafeInteger(n)&&n>=0?n:null;
};
export const knownDuration=value=>knownMinutes(value)===null?'—':duration(value);
export function attendanceDisplay(row){
  const open=row?.status==='in_progress';
  const reliable=!row?.clock_unverified&&!attendanceNeedsReview(row);
  const liveWork=open&&reliable?knownMinutes(row.live_regular_minutes):null;
  return {open,
    breakMinutes:open?(liveWork===null?null:knownMinutes(row.actual_break_minutes)):knownMinutes(row?.deducted_break_minutes),
    regularMinutes:open?liveWork:knownMinutes(row?.regular_minutes),
    payableMinutes:open?null:knownMinutes(row?.payable_minutes)};
}
