// All dates shown/confirmed use the employee's timezone and the verified UTC instant.
export function verifiedLocalDate(ms,zone){
  if(ms===null||ms===undefined||!Number.isFinite(Number(ms)))return null;
  const parts=new Intl.DateTimeFormat('en-US',{timeZone:zone,year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(new Date(Number(ms)));
  const get=t=>parts.find(p=>p.type===t)?.value;
  return `${get('year')}-${get('month')}-${get('day')}`;
}
export function savedScheduleToday(data){
  const p=data?.immediate_preview,latest=data?.schedules?.at(-1);
  if(!p||!latest||!p.saved_schedule_signature||!data.upcoming_schedule||latest.effective_date<=p.date)return null;
  let blocked='';
  if(data.clock_unavailable)blocked='Verified time is unavailable.';
  else if(!data.can_assign)blocked='Shift assignment permission is required.';
  else if(!p.same_local_date)blocked='The current and saved timezones have different local dates.';
  else if(!p.saved_today_shift)blocked='The saved schedule has no working shift today.';
  else if(p.saved_today_ended)blocked='The saved shift has already ended today.';
  else if(p.requires_reason&&!data.can_reschedule_today)blocked='Attendance correction permission is required.';
  return {blocked,shift:p.saved_today_shift,requiresReason:!!p.requires_reason,payload:{timezone:latest.timezone,days:latest.days,effective_mode:'immediate',expected_today:p.date,saved_schedule_signature:p.saved_schedule_signature}};
}
