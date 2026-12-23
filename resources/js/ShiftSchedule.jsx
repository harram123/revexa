import {Modal,AlertPopup} from './Popup';
import React,{useEffect,useRef,useState} from 'react';
import {askConfirm,askText} from './popupState.js';
import {savedScheduleToday,verifiedLocalDate} from './scheduleApply.js';
import {api} from './api';
import Icon from './Icon';
import TimezonePicker from './TimezonePicker.jsx';
import './workforce.css';

export const weekdays=['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'];
export {duration} from './workforceFormat.js';
import {duration} from './workforceFormat.js';
const defaultDays=()=>weekdays.map((_,i)=>({day:i+1,enabled:i<5,start:'09:00',end:'18:00',break_minutes:30}));
const initialRows=s=>defaultDays().map(x=>s?{...x,enabled:false,...(s.days.find(d=>d.day===x.day)?{...s.days.find(d=>d.day===x.day),enabled:true}:{})}:x);

// The serialized field is consumed by the existing People invitation form, so the
// user and the initial schedule are created atomically in one API request.
function shiftPreview(rows){const minute=v=>Number(v.slice(0,2))*60+Number(v.slice(3,5));const ranges=rows.filter(x=>x.enabled&&x.start&&x.end&&x.start!==x.end).map(x=>({day:x.day,start:(x.day-1)*1440+minute(x.start),end:(x.day-1)*1440+minute(x.end)+(x.end<x.start?1440:0)}));const conflicts=[];for(let i=0;i<ranges.length;i++)for(let j=i+1;j<ranges.length;j++)for(const offset of [-10080,0,10080]){const a=ranges[i],b=ranges[j],overlap=Math.min(a.end,b.end+offset)-Math.max(a.start,b.start+offset);if(overlap>0)conflicts.push({a:a.day,b:b.day,minutes:overlap});}return conflicts;}
function shiftLength(x){if(!x.start||!x.end)return 0;const m=v=>Number(v.slice(0,2))*60+Number(v.slice(3,5));return (m(x.end)-m(x.start)+1440)%1440;}
export function ScheduleFields({initial=null,optional=false}){
  const [enabled,setEnabled]=useState(!optional),[zone,setZone]=useState(initial?.timezone||'Asia/Karachi'),[rows,setRows]=useState(()=>initialRows(initial));
  const patch=(day,values)=>setRows(old=>old.map(x=>x.day===day?{...x,...values}:x));
  const conflicts=shiftPreview(rows);
  const payload={timezone:zone,days:rows.filter(x=>x.enabled).map(({enabled,...x})=>({...x,break_minutes:Number(x.break_minutes)}))};
  return <fieldset className="wf-schedule"><legend>Attendance schedule</legend>{optional&&<label className="wf-checkbox"><input type="checkbox" checked={enabled} onChange={e=>setEnabled(e.target.checked)}/> Assign a shift now</label>}
    {enabled&&<><TimezonePicker value={zone} onChange={setZone}/>
    <small>Choose the working days, local shift times and allowed break for each day. End before start means an overnight shift.</small>
    {conflicts.map(c=><p className="wf-error" role="alert" key={`${c.a}-${c.b}`}>{weekdays[c.a-1]} and {weekdays[c.b-1]} overlap by {duration(c.minutes)}. Adjust the shift times.</p>)}<div className="wf-days"><div className="wf-day-head"><span>Working day</span><span>Start</span><span>End</span><span>Break</span></div>{rows.map(x=><div className="wf-day" key={x.day}><label className="wf-checkbox"><input type="checkbox" checked={x.enabled} onChange={e=>patch(x.day,{enabled:e.target.checked})}/>{weekdays[x.day-1]}</label><input aria-label={`${weekdays[x.day-1]} start`} type="time" required={x.enabled} disabled={!x.enabled} value={x.start} onChange={e=>patch(x.day,{start:e.target.value})}/><input aria-label={`${weekdays[x.day-1]} end`} type="time" required={x.enabled} disabled={!x.enabled} value={x.end} onChange={e=>patch(x.day,{end:e.target.value})}/><div className="wf-break-input"><input aria-label={`${weekdays[x.day-1]} break minutes`} type="number" min="0" max="1439" step="1" required={x.enabled} disabled={!x.enabled} value={x.break_minutes} onChange={e=>patch(x.day,{break_minutes:e.target.value})}/><small>{duration(x.break_minutes)}</small>{x.enabled&&<small>{x.end<x.start?"Next day · ":""}Shift: {duration(shiftLength(x))}</small>}</div></div>)}</div>
    <button type="button" className="secondary wf-copy-shift" onClick={()=>{const first=rows.find(x=>x.enabled);if(first)setRows(old=>old.map(x=>x.enabled?{...x,start:first.start,end:first.end,break_minutes:first.break_minutes}:x))}}>Copy first selected shift to all selected days</button>
    <small>Break entry is in whole minutes: 30 = 0 hr 30 min, 60 = 1 hr 0 min. The assigned allowance is always deducted, or the actual break if longer.</small><input type="hidden" name="schedule_json" value={JSON.stringify(payload)}/></>}
  </fieldset>;
}
export function ScheduleDialog({person,close,notify}){
  const [data,setData]=useState(null),[error,setError]=useState(''),[busy,setBusy]=useState(false),[loading,setLoading]=useState(true),[retry,setRetry]=useState(0),[mode,setMode]=useState('immediate'),[forceReason,setForceReason]=useState(false);
  const submitting=useRef(false);
  useEffect(()=>{const c=new AbortController();setLoading(true);setError('');setData(null);setMode('immediate');setForceReason(false);api('/workforce/schedule/'+person.id,'GET',undefined,c.signal).then(v=>{if(!c.signal.aborted)setData(v)}).catch(e=>{if(!c.signal.aborted&&e.name!=='AbortError')setError(e.message)}).finally(()=>{if(!c.signal.aborted)setLoading(false)});return()=>c.abort()},[person.id,retry]);
  const latest=data?.schedules?.at(-1),active=data?.active_schedule,upcoming=data?.upcoming_schedule,today=data?.today_shift;
  const preview=data?.immediate_preview,quick=savedScheduleToday(data),needsReason=Boolean(preview?.requires_reason||forceReason);
  const blockedToday=mode==='immediate'&&needsReason&&!data?.can_reschedule_today;
  async function submit(schedule,fromSaved=false){
    if(submitting.current||!data?.can_assign||data.clock_unavailable)return;
    submitting.current=true;setBusy(true);setError('');
    try{
      if(schedule.effective_mode==='immediate'){
        const date=schedule.expected_today||verifiedLocalDate(data.server_now_ms,schedule.timezone);
        if(!date)throw Error('Verified local date is unavailable. Reopen this editor.');
        schedule.expected_today=date;
        const description=fromSaved?`Apply the already saved weekly schedule to ${person.name} from ${date}? Any unsaved editor changes are not included. Later assignments remain unchanged.`:`Apply the edited weekly schedule to ${person.name} from ${date}? Later assignments remain unchanged.`;
        if(needsReason){
          if(!data.can_reschedule_today)throw Error('Attendance correction permission is required for this same-day change.');
          const reason=await askText(description+' The previous shift ended or attendance exists. Only an unused automatic absence may be reused; recorded work and leave are protected.',{title:'Apply schedule today',label:'Mandatory reason',minLength:5,maxLength:2000,confirmLabel:'Apply today'});
          if(reason===null)return;schedule.reschedule_reason=reason;
        }else if(!await askConfirm(description,{title:'Apply schedule today',confirmLabel:'Apply today'}))return;
      }
      const saved=await api('/workforce/schedule/'+person.id,'PUT',schedule);
      const next=data.schedules?.find(s=>s.effective_date>saved.effective_date);
      notify('Shift saved. Effective '+saved.effective_date+(next?'. Later assignment remains scheduled for '+next.effective_date+'.':'')+'. Refresh the employee attendance clock to see the active schedule.');close();
    }catch(e){setError(e.message);if(e.status===422&&e.message.includes('Enter a reason to reschedule'))setForceReason(true)}finally{submitting.current=false;setBusy(false)}
  }
  function save(e){e.preventDefault();try{const fields=new FormData(e.currentTarget),schedule=JSON.parse(fields.get('schedule_json'));schedule.effective_mode=mode;if(mode==='custom')schedule.effective_date=fields.get('effective_date');void submit(schedule)}catch(e){setError(e.message)}}
  return <Modal title={<> <Icon name="clock"/> Shift schedule · {person.name}</>} onClose={close} busy={busy} className="wf-schedule-modal">
    {data?<form className="people-modal-form wf-schedule-form" onSubmit={save}>
      <div className="wf-schedule-scroll">
        <div className="wf-schedule-context">
          {data.clock_unavailable?<p className="wf-error">Verified time unavailable. Schedule changes require a verified clock. <button type="button" className="secondary" onClick={()=>setRetry(x=>x+1)}>Retry</button></p>:<><strong>{active||upcoming?'Employee local date':'Verified date before assignment'}: {data.schedule_local_date} · {data.schedule_timezone}</strong><small>{active?'Current assignment: '+active.effective_date:'No active assignment'}{today?' · Today: '+new Intl.DateTimeFormat('en-US',{weekday:'long',timeZone:'UTC'}).format(new Date(today.work_date+'T12:00:00Z'))+' '+formatScheduleTime(today.shift_start,today.timezone)+' – '+formatScheduleTime(today.shift_end,today.timezone):''}{preview?.old_shift_ended?' · Shift ended':''}</small>{upcoming&&<small>Next saved assignment: {upcoming.effective_date} · {upcoming.timezone}</small>}</>}
          {latest&&<small>Editor uses latest saved weekly schedule ({latest.effective_date}). Later assignments stay in place.</small>}
        </div>
        {quick&&<div className="wf-schedule-context wf-schedule-apply"><strong>Saved schedule is not active today</strong><small>The latest weekly schedule is effective {latest.effective_date}. {quick.shift?`Its shift for today would be ${formatScheduleTime(quick.shift.shift_start,quick.shift.timezone)} – ${formatScheduleTime(quick.shift.shift_end,quick.shift.timezone)} (${duration(quick.shift.scheduled_minutes)}).`:'It has no working shift today.'}</small>{quick.blocked?<small role="status">{quick.blocked}</small>:<small>Apply the saved schedule today using the button below. {quick.requiresReason?'A reason will be requested automatically. ':''}This does not change any completed attendance.</small>}</div>}
        <fieldset className="wf-schedule"><legend>Effective from — choose before saving</legend>
          <label>Apply schedule<select disabled={busy||!data.can_assign} value={mode} onChange={e=>setMode(e.target.value)}><option value="immediate">Today — immediately</option><option value="next_working_day">Next working day</option><option value="custom">Custom future date</option></select></label>
          {mode==='custom'&&<label>Effective date (employee local date)<input type="date" name="effective_date" required/></label>}
          <small>{mode==='immediate'?'Check-in opens 15 minutes before the new shift and remains available until its end. Worked attendance, approved leave and closed months are protected.':mode==='custom'?'Select a future date. Past dates cannot be changed.':'Applies from the next selected working day, excluding company holidays.'}</small>
          {mode==='immediate'&&needsReason&&<small role="status">{blockedToday?'Same-day rescheduling requires attendance correction permission. Choose a future date or contact your administrator.':'The previous shift ended or attendance exists. A reason popup will appear when you save today.'}</small>}
        </fieldset>
        <p role="note" className="wf-schedule-context">Timezone clock changes may shorten or extend a shift. Known transition conflicts within the next two years are checked when saving; existing attendance is not recalculated.</p><fieldset className="wf-schedule-edit" disabled={busy||!data.can_assign}><ScheduleFields initial={latest}/></fieldset>
      </div>
      <AlertPopup message={error} error title="Unable to save shift" onClose={()=>setError('')}/>
      <div className="wf-schedule-footer"><small>{mode==='immediate'?`Save edited schedule for today (${data.schedule_local_date||'verified employee date'})`:'Save edited schedule for a future date'}</small><div className="actions"><button className="secondary" type="button" onClick={close} disabled={busy}>Cancel</button>{quick&&<button className="secondary" type="button" disabled={busy||!!quick.blocked} onClick={()=>submit({...quick.payload},true)}>Apply saved schedule today</button>}<button disabled={busy||data.clock_unavailable||!data.can_assign||blockedToday}>{busy?'Saving…':mode==='immediate'?'Save for today':'Save future schedule'}</button></div></div>
    </form>:<><AlertPopup message={error} error title="Shift schedule" onClose={()=>setError('')}/><p>{loading?'Loading schedule…':'Unable to load shift schedule.'}</p><div className="actions"><button type="button" className="secondary" onClick={close}>Close</button>{!loading&&<button type="button" onClick={()=>setRetry(x=>x+1)}>Retry</button>}</div></>}
  </Modal>;
}
function formatScheduleTime(value,zone){return new Intl.DateTimeFormat('en-US',{timeZone:zone,hour:'numeric',minute:'2-digit',hour12:true}).format(new Date(value.replace(' ','T')+'Z'))}
