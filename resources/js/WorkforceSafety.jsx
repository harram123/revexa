import {Modal,AlertPopup,SyncNotice} from './Popup';import {askConfirm} from './popupState';
import React,{useEffect,useState} from 'react';
import {api,peekRead} from './api';
import {duration,workforceMessage} from './workforceFormat';
import TimezonePicker from './TimezonePicker';

const durationHistory=(key,value)=>key.endsWith('_minutes')&&value!==null&&value!==''&&Number.isFinite(Number(value))?duration(value):value;
function wallInput(value, timezone) {
  if (!value || !timezone) return '';
  const instant = new Date(value.replace(' ', 'T') + (/[zZ]$|[+-]\d{2}:?\d{2}$/.test(value) ? '' : 'Z'));
  if (!Number.isFinite(instant.getTime())) return '';
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
  }).formatToParts(instant);
  const values = Object.fromEntries(parts.map(({type,value}) => [type,value]));
  return `${values.year}-${values.month}-${values.day}T${values.hour}:${values.minute}:${values.second}`;
}
const clockString = value => (value.length === 16 ? value + ':00' : value).replace('T', ' ');
const fields=[['max_overtime_minutes','Maximum overtime (minutes)',0,1440],['late_grace_minutes','Late grace (minutes)',0,120],['minimum_work_minutes','Minimum payable work (minutes)',1,1440],['retroactive_leave_days','Retroactive leave window (days)',0,365],['annual_leave_days','Annual leave entitlement (working days; blank = unlimited)',0,366]];
export function Correction({row,close,done}) {
  const [busy,setBusy] = useState(false);
  const [error,setError] = useState('');
  const [history,setHistory] = useState(null);
  const [employeeId,setEmployeeId] = useState('');
  const [workDate,setWorkDate] = useState('');
  const [context,setContext] = useState(null);
  const [useUtc,setUseUtc] = useState(false);
  const [oneTimeTimezone,setOneTimeTimezone] = useState('');
  const oneTimeShift = context?.one_time_shift === true;
  const assignedTimezone = row?.timezone ?? (oneTimeShift ? oneTimeTimezone : context?.timezone);
  const inputTimezone = useUtc ? 'UTC' : assignedTimezone;

  async function loadTimezone() {
    if (busy || !employeeId || !workDate) return;
    setBusy(true);
    setError('');
    try {
      const query = new URLSearchParams({employee_id: employeeId, work_date: workDate});
      setContext(await api('/workforce/attendance/correction-context?' + query, 'GET', undefined, undefined, undefined, true));
    } catch (failure) {
      setError(failure.message);
    } finally {
      setBusy(false);
    }
  }

  async function submit(event) {
    event.preventDefault();
    if (busy || !assignedTimezone) return;
    const data = Object.fromEntries(new FormData(event.currentTarget));
    if (row?.id) data.attendance_id = row.id;
    if (oneTimeShift) {
      data.one_time_shift = {
        timezone: oneTimeTimezone, start: data.shift_start, end: data.shift_end, break_minutes: Number(data.shift_break_minutes),
      };
      delete data.shift_start;
      delete data.shift_end;
      delete data.shift_break_minutes;
    }
    if (!useUtc) data.input_timezone = assignedTimezone;
    data.clock_in = clockString(data.clock_in);
    data.clock_out = clockString(data.clock_out);
    data.break_minutes = Number(data.break_minutes);
    if (data.overtime_break_minutes === '') delete data.overtime_break_minutes;
    else data.overtime_break_minutes = Number(data.overtime_break_minutes);

    setBusy(true);
    setError('');
    try {
      const result = await api('/workforce/attendance/correct', 'POST', data);
      done(result.attendance);
    } catch (failure) {
      setError(failure.message);
    } finally {
      setBusy(false);
    }
  }

  async function loadHistory() {
    try {
      setHistory((await api('/workforce/attendance/' + row.id + '/corrections')).data);
    } catch (failure) {
      setError(failure.message);
    }
  }

  return <Modal title={row?.id ? 'Correct attendance' : 'Add manual attendance'} onClose={close} busy={busy}>
    {row?.id && <p>{row.employee_name} · {row.work_date} · {row.timezone}</p>}
    <form className="people-modal-form" onSubmit={submit}>
      {!row?.id && <>
        <div className="wf-two">
          <label>Employee ID<input name="employee_id" type="number" min="1" step="1" required readOnly={busy} value={employeeId} onChange={event=>{setEmployeeId(event.target.value);setContext(null);setUseUtc(false);setOneTimeTimezone('')}}/></label>
          <label>Work date<input name="work_date" type="date" required readOnly={busy} value={workDate} onChange={event=>{setWorkDate(event.target.value);setContext(null);setUseUtc(false);setOneTimeTimezone('')}}/></label>
        </div>
        {context ? <p>{context.employee_name}{context.timezone && ' · ' + context.timezone}</p> :
          <button className="secondary" type="button" disabled={busy || !employeeId || !workDate} onClick={loadTimezone}>Load shift details</button>}
      </>}
      {oneTimeShift && <fieldset disabled={busy} className="people-modal-form">
        <legend>One-time shift</legend>
        <p>Enter the shift worked on this date using the employee’s timezone. An end time earlier than the start falls on the next day.</p>
        <TimezonePicker value={oneTimeTimezone} onChange={zone=>{setOneTimeTimezone(zone);setUseUtc(false)}}/>
        <div className="wf-two">
          <label>Scheduled start<input name="shift_start" type="time" required/></label>
          <label>Scheduled end<input name="shift_end" type="time" required/></label>
        </div>
        <label>Scheduled break allowance (minutes)<input name="shift_break_minutes" type="number" min="0" max="1439" step="1" defaultValue="0" required/></label>
      </fieldset>}
      {assignedTimezone && <>
        <p>Enter the actual check-in and checkout in {inputTimezone}. For overnight shifts, enter the next local date for checkout when applicable.</p>
        <label>Input timezone
          <select value={useUtc ? 'utc' : 'assigned'} disabled={busy} onChange={event=>setUseUtc(event.target.value === 'utc')}>
            <option value="assigned">Assigned timezone ({assignedTimezone})</option>
            {assignedTimezone !== 'UTC' && <option value="utc">UTC</option>}
          </select>
        </label>
        <label>Check in ({inputTimezone})<input key={'in-' + inputTimezone} type="datetime-local" name="clock_in" step="1" required defaultValue={wallInput(row?.clock_in || row?.shift_start, inputTimezone)}/></label>
        <label>Check out ({inputTimezone})<input key={'out-' + inputTimezone} type="datetime-local" name="clock_out" step="1" required defaultValue={wallInput(row?.clock_out || row?.shift_end, inputTimezone)}/></label>
      </>}
      <label>Actual break minutes<input type="number" name="break_minutes" min="0" max="2880" step="1" required defaultValue={row?.actual_break_minutes ?? 0}/></label>
      <label>Of those minutes, break during overtime (optional)<input type="number" name="overtime_break_minutes" min="0" max="2880" step="1" placeholder="Use recorded break evidence if blank"/></label>
      <label>Mandatory correction reason<textarea required minLength={5} maxLength={2000} name="reason" rows={3}/></label>
      <p>Calculations use whole minutes. Exact times and original values are kept in correction history. Approved overtime returns for review when a correction is saved.</p>
      <AlertPopup message={error} error title="Attendance correction" onClose={()=>setError('')}/>
      <div className="actions">
        <button className="secondary" type="button" onClick={close} disabled={busy}>Cancel</button>
        {row?.id && <button className="secondary" type="button" onClick={loadHistory} disabled={busy}>History</button>}
        <button disabled={busy || !assignedTimezone}>Save audited correction</button>
      </div>
    </form>
    {history && <div className="wf-history"><h3>Correction history</h3>{history.length ? history.map(x=><details key={x.id}><summary>{x.created_at} UTC · Staff #{x.actor_id} · {x.reason}</summary><pre>{JSON.stringify(JSON.parse(x.before),durationHistory,2)}</pre><pre>{JSON.stringify(JSON.parse(x.after),durationHistory,2)}</pre></details>) : <p>No previous corrections.</p>}</div>}
  </Modal>;
}
export function WorkforceSettings({done}){
  const [data,D]=useState(null),[error,E]=useState(''),[busy,B]=useState(false);
  useEffect(()=>{const c=new AbortController();api('/workforce/settings','GET',undefined,c.signal).then(D).catch(e=>{if(!c.signal.aborted)E(e.message)});return()=>c.abort()},[]);
  async function act(path,method,body){if(busy)return;B(true);E('');try{const next=await api(path,method,body);if(next.policy)D(next);done?.();return true}catch(e){E(e.message);return false}finally{B(false)}}
  return <section className="panel wf-safety"><details><summary>Workforce policies (Admin)</summary><AlertPopup message={error} error title="Workforce settings" onClose={()=>E('')}/>{data&&<><form className="wf-safety-form" onSubmit={e=>{e.preventDefault();const d=Object.fromEntries(new FormData(e.currentTarget));for(const k of Object.keys(d))d[k]=d[k]===''?null:Number(d[k]);act('/workforce/settings','PUT',d)}}><h3>Attendance and leave policy</h3><p>New shifts snapshot overtime and grace settings. Existing completed attendance is unchanged. Annual entitlement is optional; balance counts assigned working days.</p><div className="wf-filters">{fields.map(([key,label,min,max])=><label key={key}>{label}<input type="number" name={key} min={min} max={max} required={key!=='annual_leave_days'} value={data.policy[key]??''} onChange={e=>D(x=>({...x,policy:{...x.policy,[key]:e.target.value}}))}/>{key.endsWith('_minutes')&&<small>{duration(data.policy[key])}</small>}</label>)}</div><button disabled={busy}>Save policy</button></form></>}</details></section>;
}
export function EmployeeWorkforceUpdates({leave=false}){
  const [data,D]=useState(()=>leave?null:peekRead('/workforce/notifications')??null),[balance,B]=useState(()=>leave?peekRead('/workforce/balance')??null:null),[error,E]=useState(''),[busy,S]=useState(false),[refresh,R]=useState(0);
  useEffect(()=>{const c=new AbortController();let running=false;const load=async()=>{if(document.hidden||!navigator.onLine||running)return;running=true;const get=(path,set)=>api(path,'GET',undefined,c.signal).then(v=>{if(!c.signal.aborted)set(v);return null}).catch(e=>{if(!c.signal.aborted&&(e.status===403||e.status===404))set(null);return e.message});try{const errors=await Promise.all(leave?[get('/workforce/balance',B)]:[get('/workforce/notifications',D)]);if(!c.signal.aborted)E(errors.filter(Boolean).join(' · '))}finally{running=false}};load();const t=setInterval(load,60000);return()=>{c.abort();clearInterval(t)}},[leave,refresh]);
  async function read(){if(!data?.data?.length||busy)return;S(true);try{await api('/workforce/notifications/read','POST',{through:data.data[0].id});R(x=>x+1)}catch(e){E(e.message)}finally{S(false)}}
  return <section className="panel wf-safety">{!leave&&<details><summary>Workforce updates {data?.unread?`(${data.unread} unread)`:''}</summary><SyncNotice message={error} title="Workforce synchronization"/>{data?.data?.length?data.data.map(x=><p key={x.id}>{!x.read_at&&<strong>New · </strong>}{workforceMessage(x.message)}<small> · {x.created_at} UTC</small></p>):<p>No workforce notifications.</p>}<button className="secondary" disabled={busy||!data?.unread} onClick={read}>Mark updates through latest as read</button></details>}{leave&&<SyncNotice message={error} title="Leave balance synchronization"/>}{leave&&balance&&<div className="wf-metrics">{[['Annual entitlement',balance.annual_entitlement??'Not set'],['Approved days',balance.annual_used],['Remaining',balance.annual_remaining??'Not limited']].map(([label,v])=><div key={label} className="wf-metric"><small>{label} · {balance.year}</small><strong>{v}</strong></div>)}</div>}</section>;
}
