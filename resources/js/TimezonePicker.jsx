import React,{useEffect,useId,useMemo,useRef,useState} from 'react';
import {api} from './api';
import {timezoneOptions,searchTimezones} from './timezoneSearch.js';
import './timezonePicker.css';

const path='/workforce/timezones';
export default function TimezonePicker({value,onChange}){
  const id=useId(),input=useRef(null),root=useRef(null),list=useRef(null);
  const [open,setOpen]=useState(false),[query,setQuery]=useState(''),[active,setActive]=useState(0),[zones,setZones]=useState(null),[loading,setLoading]=useState(false),[error,setError]=useState(''),[retry,setRetry]=useState(0);
  // Load only when the selector is used. Typing is entirely local; no requests per key.
  useEffect(()=>{
    if(!open||zones!==null)return;
    const controller=new AbortController();setLoading(true);setError('');
    api(path,'GET',undefined,controller.signal).then(data=>{
      if(controller.signal.aborted)return;
      if(!Array.isArray(data.zones)||!data.zones.length)throw Error('No timezones returned.');
      setZones(data.zones);
    }).catch(e=>{if(!controller.signal.aborted)setError(e.message||'Unable to load timezones.');}).finally(()=>{if(!controller.signal.aborted)setLoading(false)});
    return()=>controller.abort();
  },[open,zones,retry]);
  const options=useMemo(()=>timezoneOptions(zones,value),[zones,value]);
  const matches=useMemo(()=>searchTimezones(options,query),[options,query]);
  const selected=options.find(x=>x.id===value);
  const cursor=Math.min(active,Math.max(0,matches.length-1));
  const close=()=>{setOpen(false);setQuery('');setActive(0);};
  const choose=option=>{if(option){onChange(option.id);close();input.current?.focus();}};
  const start=()=>{setOpen(true);setQuery('');setActive(0);};
  function move(index){const next=Math.max(0,Math.min(matches.length-1,index));setActive(next);const el=list.current?.children[next];if(el&&list.current){const top=el.offsetTop-list.current.offsetTop;if(top<list.current.scrollTop)list.current.scrollTop=top;else if(top+el.offsetHeight>list.current.scrollTop+list.current.clientHeight)list.current.scrollTop=top+el.offsetHeight-list.current.clientHeight;}}
  function keys(e){
    if(e.key==='Escape'&&open){e.preventDefault();e.stopPropagation();close();return;}
    if(e.key==='ArrowDown'||e.key==='ArrowUp'){e.preventDefault();if(!open)start();else move(cursor+(e.key==='ArrowDown'?1:-1));return;}
    if(e.key==='Enter'){e.preventDefault();if(!open)start();else if(matches[cursor])choose(matches[cursor]);}
  }
  return <div ref={root} className="tz-picker" onBlur={e=>{if(!root.current?.contains(e.relatedTarget))close()}}>
    <label htmlFor={id}>Employee timezone</label>
    <div className="tz-input-wrap"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" width="18" height="18" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m16 16 4 4" strokeLinecap="round"/></svg>
      <input id={id} ref={input} type="text" role="combobox" autoComplete="off" spellCheck={false} aria-autocomplete="list" aria-expanded={open} aria-controls={open?id+'-list':undefined} aria-activedescendant={open&&matches.length?id+'-opt-'+cursor:undefined} value={open?query:value} placeholder="Search city, country or timezone" onFocus={()=>{if(!open)start()}} onClick={()=>{if(!open)start()}} onChange={e=>{if(!open)setOpen(true);setQuery(e.target.value);setActive(0);if(list.current)list.current.scrollTop=0;}} onKeyDown={keys}/>
      <button type="button" className="secondary tz-toggle" aria-label={open?'Close timezone suggestions':'Show timezone suggestions'} tabIndex={-1} onMouseDown={e=>e.preventDefault()} onClick={()=>{if(open)close();else{start();input.current?.focus()}}}><svg viewBox="0 0 20 20" width="16" height="16" fill="none" stroke="currentColor" strokeWidth="1.6" aria-hidden="true"><path d={open?'m5 12 5-5 5 5':'m5 8 5 5 5-5'}/></svg></button>
    </div>
    <small className="tz-selected">Selected: <strong>{value}</strong>{selected?.country?' · '+selected.country:''}</small>
    {open&&<div className="tz-results">
      {loading&&<small role="status" className="tz-message">Loading supported timezones…</small>}
      {error&&<div className="tz-message" role="status">{error} <button type="button" className="secondary" onClick={()=>setRetry(n=>n+1)}>Retry</button></div>}
      {zones!==null&&<div className="tz-result-count" role="status">{matches.length} matching timezone{matches.length===1?'':'s'}</div>}
      <div ref={list} id={id+'-list'} role="listbox" aria-label="Supported timezones" className="tz-list">
        {matches.map((option,i)=><button type="button" tabIndex={-1} key={option.id} id={id+'-opt-'+i} role="option" aria-selected={option.id===value} className={'tz-option'+(i===cursor?' focused':'')+(option.id===value?' selected':'')} onMouseDown={e=>e.preventDefault()} onClick={()=>choose(option)}><span><strong>{option.label}</strong><small>{option.id}{option.country?' · '+option.country:''}</small></span>{option.id===value&&<span aria-hidden="true">✓</span>}</button>)}
      </div>
      {zones!==null&&!matches.length&&<small className="tz-message">No match. Try a nearby city or the IANA timezone name.</small>}
    </div>}
  </div>;
}
