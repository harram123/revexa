import React from 'react';
import {allowed} from './workspacePermissions';
import {CallIcon} from './Calls';
import {navigate,pathForMessengerTab} from './navigation.js';
import './messengerTabs.css';

export default function MessengerTabs({active,busy=false,user}){
  return <nav className="crm-messenger-tabs" aria-label="Messenger views">
    {['chats',...(allowed(user,'calls.history')?['calls']:[])].map(tab=>{
      const selected=active===tab,path=pathForMessengerTab(tab),blocked=busy&&!selected;
      return <a key={tab} href={path} className={selected?'is-active':''} aria-current={selected?'page':undefined} aria-disabled={blocked||undefined}
        onClick={e=>{if(blocked){e.preventDefault();return}if(e.button!==0||e.ctrlKey||e.metaKey||e.shiftKey||e.altKey)return;e.preventDefault();navigate(path)}}>
        {tab==='calls'?<CallIcon name="phone" size={17}/>:<svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><path d="M21 11a8 8 0 0 1-8 8H7l-4 3v-7a8 8 0 0 1 8-12h2a8 8 0 0 1 8 8Z"/></svg>}
        {tab==='calls'?'Calls':'Chats'}
      </a>
    })}
  </nav>;
}
