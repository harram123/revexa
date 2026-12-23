import React,{useEffect,useRef,useState} from 'react';
import Icon from './Icon';
import './messageAlerts.css';

export function MessageAlertControls({alerts,unread}){
  const [open,setOpen]=useState(false);const root=useRef(null),trigger=useRef(null);
  useEffect(()=>{
    if(!open)return;
    const outside=e=>{if(!root.current?.contains(e.target))setOpen(false);};
    const escape=e=>{if(e.key==='Escape'){setOpen(false);trigger.current?.focus();}};
    document.addEventListener('pointerdown',outside);document.addEventListener('keydown',escape);
    return()=>{document.removeEventListener('pointerdown',outside);document.removeEventListener('keydown',escape);};
  },[open]);
  const desktop=alerts.settings.desktop&&alerts.desktopPermission==='granted';
  return <div className="crm-alert-control" ref={root}>
    <button ref={trigger} type="button" className="secondary crm-alert-bell" aria-label="Message notification settings" aria-expanded={open} title="Message notifications" onClick={()=>setOpen(x=>!x)}><Icon name="bell" size={20}/>{(unread==='999+'||Number(unread)>0)&&<span className="crm-alert-indicator" aria-hidden="true"/>}</button>
    {open&&<section className="crm-alert-popover" aria-label="Message notifications">
      <div className="crm-alert-heading"><div><h2>Message notifications</h2><small>{unread||0} unread messages</small></div><button className="crm-alert-close" type="button" aria-label="Close notification settings" onClick={()=>{setOpen(false);trigger.current?.focus()}}>×</button></div>
      <div className="crm-alert-row"><div><strong><Icon name="activity"/> Message sound</strong><small>{!alerts.settings.sound?'Muted':alerts.audioReady?'Sound enabled':'Click Test sound to unlock audio'}</small></div><button type="button" className="crm-alert-switch" role="switch" aria-label="Message sound" aria-checked={alerts.settings.sound} onClick={alerts.toggleSound}><span/></button></div>
      <div className="crm-alert-row"><div><strong><Icon name="bell"/> Desktop alerts</strong><small>{desktop?'Enabled':alerts.desktopPermission==='denied'?'Blocked in browser settings':alerts.desktopPermission==='unsupported'?'Browser not supported':'Enable Windows / browser alerts'}</small></div><button type="button" className="crm-alert-switch" role="switch" aria-label="Desktop message alerts" aria-checked={desktop} onClick={alerts.toggleDesktop}><span/></button></div>
      <div className="crm-alert-tests"><button className="secondary" type="button" onClick={alerts.testSound}>Test sound</button><button className="secondary" type="button" disabled={!desktop} onClick={alerts.testDesktop}>Test desktop</button></div>
      {alerts.feedback&&<p className="crm-alert-feedback" role="status">{alerts.feedback}</p>}
      <small className="crm-alert-note">Keep VMA SERVICES open, even in a background tab. Desktop alerts never include message text or file contents.</small>
    </section>}
  </div>;
}
export function MessageAlertToast({incoming,onOpen,onDismiss}){
  if(!incoming)return null;
  return <div className="crm-alert-toast" role="status"><span className="crm-alert-toast-icon"><Icon name="chat" size={22}/></span><button type="button" className="crm-alert-toast-link" onClick={()=>{onDismiss();onOpen();}}><strong>{incoming.label}</strong><small>Open Messenger</small></button><button type="button" className="crm-alert-close" aria-label="Dismiss message notification" onClick={onDismiss}>×</button></div>;
}
