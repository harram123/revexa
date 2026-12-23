import React,{useEffect,useRef,useState} from 'react';
import Avatar from './Avatar';
import Icon from './Icon';
import {followPage,pathForPage} from './navigation';

export default function HeaderAccountMenu({user,route,go,onLogout}){
  const [open,setOpen]=useState(false),[busy,setBusy]=useState(false),root=useRef(null),trigger=useRef(null),loggingOut=useRef(false);
  useEffect(()=>setOpen(false),[route,user.id]);
  useEffect(()=>{if(!open)return;const outside=e=>{if(!root.current?.contains(e.target))setOpen(false)};const escape=e=>{if(e.key==='Escape'){setOpen(false);trigger.current?.focus()}};document.addEventListener('pointerdown',outside);document.addEventListener('keydown',escape);return()=>{document.removeEventListener('pointerdown',outside);document.removeEventListener('keydown',escape)}},[open]);
  const logout=async()=>{if(loggingOut.current)return;loggingOut.current=true;setBusy(true);setOpen(false);try{await onLogout()}finally{loggingOut.current=false;setBusy(false)}};
  return <div className="crm-account-menu" ref={root}><button ref={trigger} type="button" className="secondary header-profile crm-account-trigger" aria-label={`Account options for ${user.name}`} aria-expanded={open} aria-controls="crm-account-options" onClick={()=>setOpen(v=>!v)} disabled={busy}><Avatar u={user} eager/><span className="header-profile-name">{user.name}<small>{user.role}</small></span><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></button>{open&&<div id="crm-account-options" className="crm-account-options"><a href={pathForPage('My profile')} onClick={e=>{followPage(e,go,'My profile');setOpen(false)}}><Icon name="settings"/> Settings</a><button type="button" onClick={logout} className="crm-account-logout"><Icon name="logout"/> Logout</button></div>}</div>;
}
