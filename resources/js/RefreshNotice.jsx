import React,{useEffect,useRef,useState} from 'react';
import {createPortal} from 'react-dom';
import Icon from './Icon';
import './refreshNotice.css';

// Call only after an explicitly requested refresh succeeds or fails. Polling stays silent.
export function reportRefresh(label,error){
  window.dispatchEvent(new CustomEvent('crm:manual-refresh-result',{detail:{label,failed:!!error,message:error?(typeof error==='string'?error:error.message||'Please try again.'):'Latest data loaded successfully.'}}));
}
export function RefreshButton({label='Refresh',busy=false,disabled=false,onClick,className=''}){
  return <button type="button" className={'secondary crm-refresh-button '+className} title={label} aria-label={label} aria-busy={busy} disabled={disabled||busy} onClick={onClick}><Icon name="refresh"/></button>;
}
export function RefreshNoticeHost(){
  const [notice,setNotice]=useState(null),timer=useRef(null);
  const dismiss=()=>{clearTimeout(timer.current);setNotice(null)};
  useEffect(()=>{const show=e=>{clearTimeout(timer.current);setNotice(e.detail);timer.current=setTimeout(()=>setNotice(null),e.detail.failed?7000:4000)};window.addEventListener('crm:manual-refresh-result',show);return()=>{window.removeEventListener('crm:manual-refresh-result',show);clearTimeout(timer.current)}},[]);
  if(!notice)return null;
  return createPortal(<div className={'crm-refresh-toast '+(notice.failed?'is-error':'')} role={notice.failed?'alert':'status'}><span className="crm-refresh-toast-icon"><Icon name={notice.failed?'warning':'check'} size={23}/></span><div><strong>{notice.label} {notice.failed?'could not refresh':'refreshed'}</strong><p>{notice.message}</p></div><button type="button" className="secondary" aria-label="Dismiss notification" title="Dismiss" onClick={dismiss}>×</button></div>,document.body);
}
