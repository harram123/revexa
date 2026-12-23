import {attendanceNeedsReview,projectAttendance} from './workforceFormat.js';

export const LIVE_STAGES=['all','in_shift','shift_ended','break','late','review','offline'];
export const LIVE_FRESH_MS=60000;
export function livePath(page=1,search='',stage='all'){
  const params=new URLSearchParams({page:String(page)});
  if(search.trim())params.set('q',search.trim().slice(0,100));
  if(LIVE_STAGES.includes(stage)&&stage!=='all')params.set('stage',stage);
  return '/workforce/live?'+params;
}
// A cached or unverified response must never start a live timer from the browser clock.
export function liveClock(anchor,tick){
  if(!anchor||!Number.isSafeInteger(anchor.server)||anchor.server<=0||!Number.isFinite(anchor.received)||!Number.isFinite(tick))return {now:null,fresh:false};
  const elapsed=Math.max(0,tick-anchor.received);
  return {now:anchor.server+Math.min(elapsed,LIVE_FRESH_MS),fresh:elapsed<LIVE_FRESH_MS};
}
export function sessionView(row,now){
  if(row?.has_open_session===false)return {state:'offline',projection:null};
  if(attendanceNeedsReview(row))return {state:'review',projection:null};
  const projection=projectAttendance(row,row.timer,now);
  if(!projection)return {state:'unverified',projection:null};
  const state=projection.cutoff_reached?'cutoff':Number(row.on_break)?'break':projection.overtime_started?'overtime':'working';
  return {state,projection};
}
export function initialWorkforceFilter(kind,route=''){
  const params=new URLSearchParams(route.includes('?')?route.slice(route.indexOf('?')+1):'');
  const valid=kind==='leave'?['pending','approved','rejected','cancelled']:kind==='overtime'?['all','pending','approved','rejected','none']:['present','in_progress','absent','approved_leave','incomplete'];
  const status=params.get('status');
  return {q:(params.get('q')||'').trim().slice(0,100),from:'',to:'',status:valid.includes(status)?status:kind==='overtime'?'all':''};
}
