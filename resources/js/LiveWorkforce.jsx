import React,{useEffect,useRef,useState} from 'react';
import {api,peekRead,refreshRead} from './api';
import Icon,{StatusDot} from './Icon';
import Avatar from './Avatar';
import {RefreshButton,reportRefresh} from './RefreshNotice';
import {Modal,SyncNotice} from './Popup';
import {duration,serverClockMilliseconds,wholeMinutes} from './workforceFormat';
import {liveClock,livePath,sessionView} from './liveWorkforce.js';
import {navigate} from './navigation';
import './workforce.css';
import './liveWorkforce.css';

const METRICS=[['all','Live','open','users','teal','Open attendance sessions'],['break','On break','on_break','clock','purple','Break active now'],['late','Late','late','clock','amber','Late open sessions'],['offline','Offline','offline','users','neutral','No open attendance']];
const EXTRA=[['in_shift','Before shift end','in_shift','teal'],['shift_ended','Shift ended','shift_ended','amber'],['review','Needs correction','needs_review','red']];
const TODAY=[['present','Present','teal'],['absent','Absent','red'],['approved_leave','Approved leave','purple'],['incomplete','Incomplete','amber']];
const STATES={offline:['Not checked in','neutral'],review:['Needs correction','red'],unverified:['Time unverified','neutral'],cutoff:['Checkout due','red'],break:['On break','purple'],overtime:['Overtime','amber'],working:['Checked in','teal']};
const count=n=>n==null?'—':Number(n).toLocaleString();
const zoneFormatters=new Map();
function localTime(raw,zone){
  if(raw==null||raw==='')return '—';
  try{if(!zoneFormatters.has(zone))zoneFormatters.set(zone,new Intl.DateTimeFormat('en-US',{timeZone:zone,hour:'numeric',minute:'2-digit',hour12:true}));return zoneFormatters.get(zone).format(typeof raw==='number'?new Date(raw):new Date(raw.replace(' ','T')+'Z'))}catch{return '—'}
}
function RouteLink({href,children,className=''}){return <a href={href} className={className} onClick={e=>{if(e.defaultPrevented||e.button!==0||e.metaKey||e.ctrlKey||e.shiftKey||e.altKey)return;e.preventDefault();navigate(href)}}>{children}</a>}
function MiniTimer({value,progress,tone,label}){
  const p=Math.max(0,Math.min(1,Number(progress)||0)),circ=2*Math.PI*13;
  return <div className={'live-mini-timer '+tone}><svg viewBox="0 0 34 34" aria-hidden="true"><circle className="live-ring-track" cx="17" cy="17" r="13"/><circle className="live-ring-value" cx="17" cy="17" r="13" transform="rotate(-90 17 17)" strokeDasharray={`${p*circ} ${circ}`}/></svg><div><strong>{value==null?'—':duration(value)}</strong><small>{label}</small></div></div>;
}
function dateTime(raw,zone){
  if(raw==null||!zone)return '—';
  try{return new Intl.DateTimeFormat('en-US',{timeZone:zone,month:'short',day:'numeric',hour:'numeric',minute:'2-digit',hour12:true}).format(typeof raw==='number'?new Date(raw):new Date(raw.replace(' ','T')+'Z'))}catch{return '—'}
}
function Badge({label,tone}){return <span className={'live-state '+tone}><span/>{label}</span>}
function PortalStatus({row,live}){return <small className="live-portal-status"><StatusDot live={live&&Number(row.portal_online)===1} tone={Number(row.portal_online)===1?'green':'neutral'}/>{row.portal_online==null?'Portal status unavailable':`${live?'':'Last snapshot: '}Portal ${Number(row.portal_online)===1?'online':'offline'}`}</small>}
function Person({row,live}){return <div className="live-card-person"><Avatar u={row}/><div><strong>{row.name}</strong><small>{row.employee_code||`#${row.user_id}`}{row.department?` · ${row.department}`:''}</small><PortalStatus row={row} live={live}/>{row.account_status!=='active'&&<small>{row.account_status} account</small>}</div></div>}
function WorkCard({row,now,live,onOpen}){
  const {state,projection:p}=sessionView(row,now),[label,tone]=STATES[state];const off=state==='offline';
  return <button type="button" className={'live-employee-card '+tone+(Number(row.late_minutes)>0?' is-late':'')} onClick={onOpen} aria-label={'View workforce details for '+row.name}>
    <div className="live-card-top"><Person row={row} live={live}/><Icon name="right" size={17}/></div>
    <div className="live-card-badges"><Badge label={label} tone={tone}/>{!off&&Number(row.late_minutes)>0&&<Badge label={`${duration(row.late_minutes)} late`} tone="amber"/>}</div>
    {off?<div className="live-offline-card"><Icon name="clock" size={24}/><strong>No open attendance</strong><small>Employee is not currently checked in.</small></div>:<><div className="live-card-shift"><small>ASSIGNED SHIFT</small><strong>{dateTime(row.shift_start,row.timezone)} – {dateTime(row.shift_end,row.timezone)}</strong><small>{row.timezone} {now!=null?` · ${live?'Local now':'Last estimate'} ${localTime(now,row.timezone)}`:''}</small></div>
    <div className="live-card-timers"><MiniTimer tone="teal" value={p?.clock_in_minutes} progress={p?.clock_in_progress} label="Clock-in timer"/><MiniTimer tone="amber" value={p?.overtime_minutes} progress={p?.overtime_progress} label="Overtime"/></div>
    <div className="live-card-facts"><div><small>Clocked in</small><strong>{localTime(row.clock_in,row.timezone)}</strong></div><div><small>Break used / allowed</small><strong>{p?duration(p.actual_break_minutes):'—'} / {duration(row.break_allowance_minutes)}</strong></div></div></>}
    <div className="live-card-bottom"><small>{off?'Attendance details':p?`${live?'Regular worked':'Last regular estimate'}: ${duration(p.live_regular_minutes)}`:'Working time unavailable'}</small><span>View details <Icon name="arrow" size={14}/></span></div>
  </button>;
}
function Detail({row,now,live,onClose}){
  if(!row)return <Modal title="Employee details" className="live-detail-modal" onClose={onClose}><p>This employee is no longer in the selected list. Select their current status to view updated details.</p><div className="actions"><button type="button" className="secondary" onClick={onClose}>Close</button></div></Modal>;
  const {state,projection:p}=sessionView(row,now),[label,tone]=STATES[state];const off=state==='offline';
  const end=Date.parse((row.shift_end||'').replace(' ','T')+'Z');const remaining=Number.isFinite(end)&&now!=null?wholeMinutes(now,end):null;
  const info=(heading,main,sub,extra)=> <div className="live-detail-field"><small>{heading}</small><div className="live-detail-value">{main}</div>{sub&&<span>{sub}</span>}{extra}</div>;
  return <Modal title={<><Avatar u={row}/><span className="live-detail-title"><strong>{row.name}</strong><small>{row.employee_code||`#${row.user_id}`} {row.department?` · ${row.department}`:''}</small></span></>} className="live-detail-modal" onClose={onClose}>
    <div className="live-detail-status"><Badge label={label} tone={tone}/>{!off&&Number(row.late_minutes)>0&&<Badge label={`${duration(row.late_minutes)} late`} tone="amber"/>}<PortalStatus row={row} live={live}/></div>
    {!off&&!live&&<p className="live-detail-notice">Showing the last available attendance estimate. Timers resume after verified synchronization.</p>}
    {off?<div className="live-offline-card"><Icon name="clock" size={28}/><strong>No open attendance session</strong><small>Portal presence and attendance are independent.</small></div>:<div className="live-detail-grid">
      {info('ATTENDANCE',label,row.account_status!=='active'?`${row.account_status} account`:'Open attendance session')}
      {info('ASSIGNED SHIFT',`${dateTime(row.shift_start,row.timezone)} – ${dateTime(row.shift_end,row.timezone)}`,row.timezone,remaining!=null?<span>{remaining?`Ends in ${duration(remaining)}`:'Scheduled shift ended'}</span>:null)}
      {info('CLOCKED IN',dateTime(row.clock_in,row.timezone),'Employee local time')}
      {info('CLOCK-IN TIMER',<MiniTimer tone="teal" value={p?.clock_in_minutes} progress={p?.clock_in_progress} label="Elapsed before shift end"/>,p?`Regular worked ${duration(p.live_regular_minutes)} · actual breaks only`:'Timer unavailable')}
      {info('OVERTIME TIMER',<MiniTimer tone="amber" value={p?.overtime_minutes} progress={p?.overtime_progress} label="Calculated overtime"/>, 'Not payable until approved')}
      {info('BREAK TIME',Number(row.on_break)?'On break':'Not on break',p?`Used ${duration(p.actual_break_minutes)}`:'Break time unavailable',<span>Allowance {duration(row.break_allowance_minutes)}</span>)}
      {info('WORK + BREAK',p?duration(p.session_minutes):'—','Total elapsed since check-in')}
      {info('LATE ARRIVAL',duration(row.late_minutes),Number(row.late_minutes)>0?'Late based on assigned shift':'No recorded late minutes')}
      {info('AUTO-CHECKOUT',dateTime(row.timer?.cutoff_ms,row.timezone),'Existing policy cutoff')}
    </div>}
    <div className="live-detail-footer"><RouteLink href={'/attendance?'+new URLSearchParams({q:String(row.name||'').slice(0,100)})} className="secondary live-detail-link">Search attendance <Icon name="arrow" size={15}/></RouteLink><button type="button" className="secondary" onClick={onClose}>Close</button></div>
  </Modal>;
}
export default function LiveWorkforce(){
  const [selected,setSelected]=useState(null);
  const [draft,setDraft]=useState(''),[search,setSearch]=useState(''),[stage,setStage]=useState('all'),[page,setPage]=useState(1),[tick,setTick]=useState(()=>performance.now());
  const path=livePath(page,search,stage),[snapshot,setSnapshot]=useState(()=>({path,data:peekRead(path)??null,anchor:null}));
  const [error,setError]=useState(''),[busy,setBusy]=useState(false),[paused,setPaused]=useState(false),[online,setOnline]=useState(()=>navigator.onLine);
  const loadRef=useRef(null),retryAt=useRef(0);
  // One shared monotonic clock for the whole page, rather than a network request per employee.
  useEffect(()=>{const t=setInterval(()=>{if(!document.hidden)setTick(performance.now())},1000);const update=()=>{setOnline(navigator.onLine);setTick(performance.now())};window.addEventListener('online',update);window.addEventListener('offline',update);document.addEventListener('visibilitychange',update);return()=>{clearInterval(t);window.removeEventListener('online',update);window.removeEventListener('offline',update);document.removeEventListener('visibilitychange',update)}},[]);
  useEffect(()=>{
    const c=new AbortController();let running=false,retryTimer;
    const cached=peekRead(path);let hasData=cached!==undefined&&cached!==null;
    setSnapshot({path,data:cached??null,anchor:null});setError('');setBusy(!hasData);
    const load=async(fresh=false,explicit=false)=>{
      if(document.hidden||!navigator.onLine||running||performance.now()<retryAt.current){if(explicit)reportRefresh('Live workforce',!navigator.onLine?'You are offline. Reconnect and try again.':'Synchronization is temporarily busy. Try again shortly.');return;}
      running=true;if(explicit||!hasData)setBusy(true);
      try{
        const x=await (fresh===true?refreshRead(path,c.signal):api(path,'GET',undefined,c.signal));
        if(c.signal.aborted)return;
        const received=performance.now(),server=serverClockMilliseconds(x);
        retryAt.current=0;hasData=true;setPaused(false);setSnapshot({path,data:x,anchor:server===null?null:{server,received}});setTick(received);setError('');
        if(explicit)reportRefresh('Live workforce',server===null?'Records loaded, but verified attendance time is unavailable.':undefined);
        if(page>x.rows?.last_page&&x.rows.last_page>0)setPage(x.rows.last_page);
      }catch(e){
        if(c.signal.aborted)return;
        if(explicit)reportRefresh('Live workforce',e);
        if(e.status===429){retryAt.current=performance.now()+Math.max(30000,e.retryAfterMs??30000);setPaused(true);setError('');clearTimeout(retryTimer);retryTimer=setTimeout(()=>load(),Math.min(2147483647,Math.max(1000,retryAt.current-performance.now())));}
        else{retryAt.current=0;setPaused(false);setError(e.message);if(e.status===403||e.status===404){hasData=false;setSnapshot({path,data:null,anchor:null});}}
      }finally{running=false;if(!c.signal.aborted)setBusy(false)}
    };
    const scheduleRetry=()=>{if(performance.now()<retryAt.current){setPaused(true);clearTimeout(retryTimer);retryTimer=setTimeout(()=>load(),Math.min(2147483647,Math.max(1000,retryAt.current-performance.now())))}else load()};
    loadRef.current=load;scheduleRetry();
    const t=setInterval(()=>load(),30000+Math.floor(Math.random()*3000)),visible=()=>{if(!document.hidden)scheduleRetry()},reconnect=()=>scheduleRetry(),manual=()=>load(true);
    document.addEventListener('visibilitychange',visible);window.addEventListener('online',reconnect);window.addEventListener('crm:refresh-workspace',manual);
    return()=>{c.abort();loadRef.current=null;clearInterval(t);clearTimeout(retryTimer);document.removeEventListener('visibilitychange',visible);window.removeEventListener('online',reconnect);window.removeEventListener('crm:refresh-workspace',manual)};
  },[path,page]);
  const current=snapshot.path===path?snapshot:null,data=current?.data,clock=liveClock(current?.anchor,tick),live=clock.fresh&&online&&!error&&!paused;
  const now=clock.now??serverClockMilliseconds(data),rows=data?.rows?.data??[],total=data?.rows?.total;
  const selectStage=value=>{setSelected(null);setStage(value);setPage(1)};
  return <section className="panel wf-safety live-command" aria-label="Live workforce command center">
    <header className="live-heading"><div><div className="live-kicker"><Icon name="activity" size={15}/> REAL-TIME WORKFORCE</div><h2>Employee live status</h2><p>Monitor checked-in, on-break, late and offline employees across their assigned timezones.</p></div><div className="live-head-actions"><span className={'live-sync '+(live?'teal':'neutral')}><StatusDot live={live} tone={live?'green':'neutral'}/>{live?'Live':!online?'Offline':paused?'Retrying sync':busy?'Synchronizing':'Snapshot'}</span><RefreshButton label="Refresh live workforce" busy={busy} disabled={paused} onClick={()=>loadRef.current?.(true,true)}/></div></header>
    <SyncNotice message={error} title="Workforce synchronization"/>{paused&&<p className="live-notice" role="status">Refresh temporarily paused. The server retry window is respected.</p>}{data&&(!live||!current?.anchor)&&<p className="live-notice" role="status">{!serverClockMilliseconds(data)?'Verified attendance time unavailable. Timers are not running.':'Showing the last available estimate. Live timing resumes after synchronization.'}</p>}
    <div className="live-metrics" aria-label="Workforce summary">{METRICS.map(([key,label,field,icon,tone,desc])=><button type="button" key={key} className={'live-metric '+tone+(stage===key?' selected':'')} aria-pressed={stage===key} disabled={busy||paused} onClick={()=>selectStage(key)}><span className="live-metric-icon"><Icon name={icon}/></span><span><small>{label}</small><strong>{count(data?.[field])}</strong><small>{desc}</small></span><Icon name="arrow" size={15}/></button>)}</div>
    <div className="live-tabs" aria-label="Filter employees">{[...METRICS.map(([k,l,f,i,t])=>[k,l,f,t]),...EXTRA].map(([key,label,field,tone])=><button type="button" key={key} className={'live-tab '+tone+(stage===key?' selected':'')} aria-pressed={stage===key} disabled={busy||paused||(['in_shift','shift_ended'].includes(key)&&data?.[field]==null)} onClick={()=>selectStage(key)}><span className="live-tab-dot"/>{label}<span className="live-tab-count">{count(data?.[field])}</span></button>)}</div>
    <div className="live-card-section"><div className="live-table-head"><div><h3>{stage==='offline'?'Employees without open attendance':stage==='break'?'Employees on break':stage==='late'?'Late employees':'Live employees'}</h3><p>{total==null?'Waiting for data':`${count(total)} matching ${stage==='offline'?'employees':'sessions'}`}</p></div><form className="live-search" onSubmit={e=>{e.preventDefault();setSearch(draft.trim());setPage(1)}}><label className="live-search-field"><Icon name="search"/><input aria-label="Search employees" placeholder="Name, email or employee ID" value={draft} maxLength={100} onChange={e=>setDraft(e.target.value)}/></label><button type="submit" className="secondary" disabled={busy||paused}>Search</button>{(draft||search||stage!=='all')&&<button type="button" className="secondary" disabled={busy||paused} onClick={()=>{setDraft('');setSearch('');setStage('all');setPage(1)}}>Clear</button>}</form></div>
    <div className="live-card-grid" aria-busy={busy&&!data}>{rows.map(row=><WorkCard key={row.id} row={row} now={now} live={live} onOpen={()=>setSelected(row.id)}/>)}</div>{!rows.length&&<div className="live-empty"><Icon name="users" size={26}/><strong>{data?'No matching employees':busy?'Loading employees…':'No synchronized employees'}</strong><small>{data?'Adjust the search or choose another status.':'Refresh to load workforce data.'}</small></div>}</div>
    <details className="live-secondary-insights"><summary>Attendance insights & pending approvals</summary><div className="live-insights"><div className="live-today"><div className="live-subheading"><strong>Today's recorded attendance</strong><small>Employee-local work dates · finalized records</small></div><div className="live-today-grid">{TODAY.map(([key,label,tone])=><div key={key}><span className={'live-today-dot '+tone}/><small>{label}</small><strong>{count(data?.today?.[key])}</strong></div>)}</div></div>{data?.approvals&&(data.approvals.leave!=null||data.approvals.overtime!=null)&&<div className="live-approvals"><div className="live-subheading"><strong>Awaiting review</strong><small>All-time pending requests</small></div><div className="live-approval-links">{data.approvals.leave!=null&&<RouteLink href="/leave?status=pending" className="live-approval"><Icon name="mail"/><span>Leave <strong>{count(data.approvals.leave)}</strong></span><Icon name="arrow" size={15}/></RouteLink>}{data.approvals.overtime!=null&&<RouteLink href="/overtime?status=pending" className="live-approval"><Icon name="clock"/><span>Overtime <strong>{count(data.approvals.overtime)}</strong></span><Icon name="arrow" size={15}/></RouteLink>}</div></div>}</div></details>
    {selected!==null&&<Detail row={rows.find(row=>row.id===selected)} now={now} live={live} onClose={()=>setSelected(null)}/>}
    <div className="live-footer"><small>Offline means no open attendance; portal presence is separate. Status filters may overlap. Overtime requires approval.</small><div className="pager"><button type="button" className="secondary" disabled={busy||paused||page<=1} onClick={()=>setPage(x=>x-1)}><Icon name="left" size={15}/> Previous</button><small>Page {page} of {data?.rows?.last_page??1}</small><button type="button" className="secondary" disabled={busy||paused||page>=(data?.rows?.last_page??1)} onClick={()=>setPage(x=>x+1)}>Next <Icon name="right" size={15}/></button></div></div>
  </section>;
}
