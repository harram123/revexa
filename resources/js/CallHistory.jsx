import {RefreshButton,reportRefresh} from './RefreshNotice';
import {AlertPopup,SyncNotice} from './Popup';
import React,{useCallback,useEffect,useRef,useState} from 'react';
import {api,peekRead,refreshRead} from './api';
import Avatar from './Avatar';
import {CallIcon,useCalls} from './Calls';
import MessengerTabs from './MessengerTabs';
import {callStates,durationLabel,historyQuery} from './callHistoryFormat';
import './callHistory.css';

const initial={scope:'mine',kind:'',state:'',direction:'',from:'',to:''};
const stamp=value=>value?new Date(value).toLocaleString([],{dateStyle:'medium',timeStyle:'short'}):'—';
const direction=c=>c.direction==='incoming'?'↙ Incoming':c.direction==='outgoing'?'↗ Outgoing':'Company call';
const type=c=>c.kind==='video'?'Video':'Voice';
const label=c=>callStates[c.state]||c.state;
const personName=p=>p?.name||'Unknown user';
function Face({person}){return <Avatar u={person} className="cvchat-avatar" style={{'--avatar-hue':(Number(person?.id||1)*47)%360}}/>}
function RefreshIcon(){return <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><path d="M20 7v5h-5M4 17v-5h5M5 8a8 8 0 0 1 13-2l2 6M4 12l2 6a8 8 0 0 0 13-2"/></svg>}
function Arrow({next=false}){return <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><path d={next?'m9 18 6-6-6-6':'m15 18-6-6 6-6'}/></svg>}
function Person({person}){return <div className="ch-person"><Avatar u={person}/><strong>{personName(person)}</strong></div>}

export default function CallHistory({user}){
  const calls=useCalls();
  const [draft,setDraft]=useState(initial),[filters,setFilters]=useState(initial),[page,setPage]=useState(()=>peekRead(historyQuery(initial,null))??{data:[],next_cursor:null}),[stack,setStack]=useState([null]),[busy,setBusy]=useState(()=>peekRead(historyQuery(initial,null))===undefined),[error,setError]=useState(''),[filterOpen,setFilterOpen]=useState(false),[selectedId,setSelectedId]=useState(null),[validationError,setValidationError]=useState(''),[refreshing,setRefreshing]=useState(false);
  const req=useRef(null),scroll=useRef(null),loadedUrl=useRef(peekRead(historyQuery(initial,null))!==undefined?historyQuery(initial,null):null);
  const load=useCallback((selected,pages,manual=false)=>{
    let url;try{url=historyQuery(selected,pages[pages.length-1])}catch(e){setError(e.message);return}
    const first=loadedUrl.current!==url;req.current?.abort();const c=new AbortController();req.current=c;setRefreshing(manual);if(first||manual)setError('');if(first){const cached=peekRead(url);setBusy(cached===undefined);setPage(cached??{data:[],next_cursor:null});setSelectedId(null);loadedUrl.current=cached!==undefined?url:null;}else setBusy(false);setStack(pages);setFilters(selected);
    (manual?refreshRead(url,c.signal):api(url,'GET',undefined,c.signal)).then(v=>{if(req.current===c){loadedUrl.current=url;setPage(v);setError('');if(manual)reportRefresh('Call history');if(first&&scroll.current)scroll.current.scrollTop=0}}).catch(e=>{if(req.current===c&&e.name!=='AbortError'){setError(e.message);if(manual)reportRefresh('Call history',e);if(e.status===403||e.status===404){loadedUrl.current=null;setPage({data:[],next_cursor:null})}}}).finally(()=>{if(req.current===c){req.current=null;setBusy(false);setRefreshing(false)}});
  },[]);
  useEffect(()=>{setDraft(initial);load(initial,[null]);return()=>{req.current?.abort();req.current=null}},[load,user.id]);
  // No extra polling: reuse the shared call provider and refresh after a call ends.
  const wasActive=useRef(false);
  useEffect(()=>{if(wasActive.current&&!calls?.active)load(filters,stack);wasActive.current=!!calls?.active},[calls?.active,filters,stack,load]);
  useEffect(()=>{let timer;const f=()=>{clearTimeout(timer);if(!document.hidden&&!calls?.active)timer=setTimeout(()=>load(filters,stack),900)};window.addEventListener('crm:call-changed',f);return()=>{clearTimeout(timer);window.removeEventListener('crm:call-changed',f)}},[filters,stack,calls?.active,load]);
  const change=(name,value)=>setDraft(d=>({...d,[name]:value}));
  const switchScope=scope=>{const f={...filters,scope,direction:''};setDraft(f);load(f,[null])};
  const all=filters.scope==='all';
  const selected=page.data.find(c=>c.id===selectedId)||null;
  const filterCount=['kind','state','direction','from','to'].filter(k=>filters[k]).length;
  const callback=c=>{if(!all&&c.can_call_back&&calls?.supported&&!calls.active)calls.start(c.peer,c.kind)};
  return <div className={'cvchat ch-messenger '+(selected?'cvchat-selected':'')}>
    <section className="cvchat-contacts" aria-label="Call history">
      <div className="cvchat-listhead">
        <div className="cvchat-kicker">TEAM MESSENGER</div><MessengerTabs active="calls" user={user}/>
        <div className="cvchat-titleline"><h2>Calls</h2><button className="cvchat-tool" type="button" title="Refresh call history" aria-label="Refresh call history" disabled={busy||refreshing} aria-busy={refreshing} onClick={()=>load(filters,stack,true)}><RefreshIcon/></button></div>
        <p className="ch-subtitle">Voice, video and missed calls</p>
        {user.role==='admin'&&<div className="ch-scope" aria-label="History scope"><button type="button" aria-pressed={!all} disabled={busy} onClick={()=>switchScope('mine')}>My calls</button><button type="button" aria-pressed={all} disabled={busy} onClick={()=>switchScope('all')}>Company calls</button></div>}
        <button className="ch-filter-toggle" type="button" aria-expanded={filterOpen} aria-controls="crm-call-filters" onClick={()=>setFilterOpen(x=>!x)}><span>Filters{filterCount?` (${filterCount})`:''}</span><span aria-hidden="true">{filterOpen?'−':'+'}</span></button>
      </div>
      <div className="cvchat-contactscroll ch-list" ref={scroll}>
        <AlertPopup message={validationError} error title="Call filters" onClose={()=>setValidationError('')}/>{filterOpen&&<form id="crm-call-filters" className="ch-filters" onSubmit={e=>{e.preventDefault();if(draft.from&&draft.to&&draft.from>draft.to){setValidationError('End date must be on or after start date.');return}load(draft,[null]);setFilterOpen(false)}}>
          <div className="crm-popup-header"><strong>Call filters</strong><button type="button" className="secondary crm-popup-close" aria-label="Close filters" title="Close" onClick={()=>setFilterOpen(false)}>×</button></div><label>Call type<select aria-label="Call type" value={draft.kind} onChange={e=>change('kind',e.target.value)}><option value="">All types</option><option value="voice">Voice / audio</option><option value="video">Video</option></select></label>
          <label>Status<select aria-label="Status" value={draft.state} onChange={e=>change('state',e.target.value)}><option value="">All statuses</option>{Object.entries(callStates).map(([key,value])=><option key={key} value={key}>{value}</option>)}</select></label>
          {!all&&<label>Direction<select aria-label="Direction" value={draft.direction} onChange={e=>change('direction',e.target.value)}><option value="">All directions</option><option value="incoming">Incoming</option><option value="outgoing">Outgoing</option></select></label>}
          <label>From date<input type="date" value={draft.from} onChange={e=>change('from',e.target.value)}/></label><label>To date<input type="date" value={draft.to} onChange={e=>change('to',e.target.value)}/></label>
          <div className="ch-filter-actions"><button disabled={busy}>Apply</button><button type="button" className="secondary" disabled={busy} onClick={()=>{const f={...initial,scope:filters.scope};setDraft(f);load(f,[null]);setFilterOpen(false)}}>Reset</button></div>
        </form>}
        <SyncNotice message={error} title="Call history"><RefreshButton label="Refresh call history" busy={refreshing} onClick={()=>load(filters,stack,true)}/></SyncNotice>
        {busy?<div className="cvchat-listnotice" role="status">Loading calls…</div>:!page.data.length&&!error?<div className="ch-list-empty"><CallIcon name="phone" size={28}/><strong>No calls found</strong><small>Your call history will appear here.</small></div>:null}
        {page.data.map(c=><button className={'cvchat-contact ch-call-row '+(selectedId===c.id?'is-active':'')} type="button" key={c.id} onClick={()=>setSelectedId(c.id)} aria-label={`${type(c)} call: ${all?personName(c.caller)+' to '+personName(c.callee):personName(c.peer)}, ${label(c)}, ${stamp(c.created_at)}`} aria-pressed={selectedId===c.id}>
          <Face person={all?c.caller:c.peer}/>
          <span className="cvchat-contactcopy"><span className="cvchat-contacttop"><strong>{all?personName(c.caller):personName(c.peer)}</strong><small>{c.created_at?new Date(c.created_at).toLocaleDateString([],{month:'short',day:'numeric'}):'—'}</small></span>
            {all&&<span className="ch-recipient">To {personName(c.callee)}</span>}
            <span className="ch-row-meta"><span className={'ch-row-status ch-'+c.state}><CallIcon name={c.kind==='video'?'video':'phone'} size={14}/>{type(c)} · {label(c)}</span></span>
            <span className="cvchat-contactbottom"><span>{direction(c)}</span><small>{durationLabel(c.duration_seconds)}</small></span>
          </span>
        </button>)}
      </div>
      <div className="cvchat-contactpager"><button className="cvchat-tool" aria-label="Previous calls" title="Previous calls" type="button" disabled={busy||stack.length===1} onClick={()=>load(filters,stack.slice(0,-1))}><Arrow/></button><small>Page {stack.length} · {page.data.length} calls</small><button className="cvchat-tool" aria-label="Next calls" title="Next calls" type="button" disabled={busy||!page.next_cursor} onClick={()=>load(filters,[...stack,page.next_cursor])}><Arrow next/></button></div>
    </section>
    {selected?<section className="cvchat-thread ch-detail" aria-label="Call details">
      <div className="cvchat-threadhead"><button className="cvchat-tool" aria-label="Back to call list" title="Back to call list" type="button" onClick={()=>setSelectedId(null)}><Arrow/></button><Face person={all?selected.caller:selected.peer}/><div className="cvchat-threadperson"><strong>{all?'Company call':personName(selected.peer)}</strong><small>{type(selected)} call · {direction(selected)}</small></div></div>
      <div className="ch-detail-scroll"><div className="ch-detail-card">
        <div className="ch-detail-icon"><CallIcon name={selected.kind==='video'?'video':'phone'} size={30}/></div><h2>{type(selected)} call</h2><span className={'ch-state ch-'+selected.state}>{label(selected)}</span>
        <div className="ch-participants"><Person person={selected.caller}/><span>to</span><Person person={selected.callee}/></div>
        <dl className="ch-facts"><div><dt>Started</dt><dd>{stamp(selected.created_at)}</dd></div><div><dt>Accepted</dt><dd>{stamp(selected.accepted_at)}</dd></div><div><dt>Media connected</dt><dd>{stamp(selected.connected_at)}</dd></div><div><dt>Ended</dt><dd>{stamp(selected.ended_at)}</dd></div><div><dt>Recorded duration</dt><dd>{durationLabel(selected.duration_seconds)}</dd></div></dl>
        {!all&&<button type="button" className="ch-callback" disabled={!selected.can_call_back||!calls?.supported||calls?.active} onClick={()=>callback(selected)}><CallIcon name={selected.kind==='video'?'video':'phone'} size={18}/> Call again</button>}
        <p className="ch-note">Times use your browser time zone. {selected.duration_basis==='connection'?'Duration starts when both browsers report a media connection; reconnect intervals are included.':'Legacy duration is acceptance-to-end, not verified talk time.'} No audio or video is recorded.</p>
      </div></div>
    </section>:<section className="cvchat-empty" aria-label="Call history details"><div className="cvchat-emptyicon"><CallIcon name="phone" size={38}/></div><span className="cvchat-kicker">PRIVATE TEAM COMMUNICATION</span><h2>Call history</h2><p>Select a call to view its participants, status, start and end time, and duration.</p><div className="cvchat-security">{all?'Administrator view · Company call metadata':'Your incoming and outgoing calls'} · No recordings</div></section>}
  </div>;
}
