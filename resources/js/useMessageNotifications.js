import {useEffect,useRef,useState} from 'react';
import {api} from './api';
import {createTabLease} from './tabLease';
import {allowed} from './workspacePermissions';
import {canDesktopNotify,getSharedAlertCursor,newestCursor,newMessageBatch,playMessageChime,readNotificationSettings,storeAlertCursor} from './messageNotifications';

const safeStorage={getItem:key=>localStorage.getItem(key),setItem:(key,value)=>localStorage.setItem(key,value)};
const permission=()=>globalThis.Notification?.permission||'unsupported';
const supportedAudio=()=>!!(globalThis.AudioContext||globalThis.webkitAudioContext);

export function useMessageNotifications(user,connected,onOpen){
  const owner=user?.id??null,enabled=!!owner&&allowed(user,'messenger.access');
  const [preferences,setPreferences]=useState({owner:null,sound:true,desktop:false});
  const [audioReady,setAudioReady]=useState(false),[desktopPermission,setDesktopPermission]=useState(permission);
  const [incoming,setIncoming]=useState(null),[unreadState,setUnreadState]=useState(null),[feedback,setFeedback]=useState('');
  const settings=preferences.owner===owner?preferences:{owner,...readNotificationSettings(safeStorage,owner)};
  const refs=useRef({}),audio=useRef(null),notice=useRef(null),lastSound=useRef(0),dismissTimer=useRef(null);
  refs.current={owner,enabled,settings,connected,onOpen};
  async function unlock(){
    if(!supportedAudio())return false;
    try{if(!audio.current||audio.current.state==='closed'){audio.current=new (globalThis.AudioContext||globalThis.webkitAudioContext)();}
      if(audio.current.state!=='running')await audio.current.resume();
      const ready=audio.current.state==='running';setAudioReady(ready);return ready;
    }catch{return false;}
  }
  useEffect(()=>{
    // Browser autoplay policies require a gesture; login clicks also unlock audio.
    const gesture=()=>{if(refs.current.settings.sound&&audio.current?.state!=='running')void unlock();};
    const refreshPermission=()=>setDesktopPermission(permission());
    window.addEventListener('pointerdown',gesture,true);window.addEventListener('keydown',gesture,true);window.addEventListener('focus',refreshPermission);
    document.addEventListener('visibilitychange',refreshPermission);
    return()=>{window.removeEventListener('pointerdown',gesture,true);window.removeEventListener('keydown',gesture,true);window.removeEventListener('focus',refreshPermission);document.removeEventListener('visibilitychange',refreshPermission);audio.current?.close().catch(()=>{});};
  },[]);
  useEffect(()=>{
    setPreferences({owner,...readNotificationSettings(safeStorage,owner)});setFeedback('');setIncoming(null);setUnreadState(null);lastSound.current=0;
    if(!owner)return;
    const storage=e=>{if(e.key==='crm-message-alert-settings:'+owner)setPreferences({owner,...readNotificationSettings(safeStorage,owner)});};
    window.addEventListener('storage',storage);return()=>window.removeEventListener('storage',storage);
  },[owner]);
  const updateSettings=changes=>{
    const value={...refs.current.settings,...changes,owner};setPreferences(value);refs.current.settings=value;
    try{safeStorage.setItem('crm-message-alert-settings:'+owner,JSON.stringify({sound:value.sound,desktop:value.desktop}));}catch{}
    if(changes.desktop===false){notice.current?.close();notice.current=null;}
  };
  const toggleSound=async()=>{
    const next=!refs.current.settings.sound;updateSettings({sound:next});
    if(!next){setFeedback('Message sound muted.');return;}
    const ready=await unlock();if(refs.current.owner!==owner)return;
    if(ready)playMessageChime(audio.current);setFeedback(ready?'Message sound enabled.':'Click Test sound to allow audio in this browser.');
  };
  const testSound=async()=>{const ready=await unlock();if(refs.current.owner!==owner)return;setFeedback(ready&&playMessageChime(audio.current)?'Test sound played.':'Sound is unavailable or blocked by your browser.');};
  const toggleDesktop=async()=>{
    if(refs.current.settings.desktop&&permission()==='granted'){updateSettings({desktop:false});setFeedback('Desktop message alerts disabled.');return;}
    if(!globalThis.Notification||!globalThis.isSecureContext){setFeedback('Desktop alerts need a supported browser on localhost or HTTPS.');return;}
    try{const result=permission()==='granted'?'granted':await Notification.requestPermission();if(refs.current.owner!==owner)return;
      setDesktopPermission(result);updateSettings({desktop:result==='granted'});
      setFeedback(result==='granted'?'Desktop alerts enabled. Keep VMA SERVICES open.':result==='denied'?'Notifications are blocked. Allow them in browser site settings.':'Notification permission was not granted.');
    }catch{setFeedback('Desktop notifications are unavailable in this browser.');}
  };
  const testDesktop=()=>{
    if(permission()!=='granted'||!refs.current.settings.desktop){setFeedback('Enable desktop alerts first.');return;}
    try{notice.current?.close();notice.current=new Notification('VMA SERVICES — test notification',{body:'Desktop notifications are working.',tag:'crm-message-test-'+owner,silent:true});setFeedback('Test notification sent to your desktop.');}catch{setFeedback('Desktop notification failed. Check browser and Windows settings.');}
  };
  const dismiss=()=>{clearTimeout(dismissTimer.current);setIncoming(null);};
  useEffect(()=>{
    setIncoming(null);setUnreadState(null);
    if(!enabled)return;
    let alive=true,busy=false,timer=null,scheduled=null,cursor=null,lastPoll=0,failures=0;
    const controller=new AbortController(),lease=createTabLease('message-alerts',owner);
    const valid=()=>alive&&refs.current.owner===owner&&refs.current.enabled;
    const closeNotification=()=>{notice.current?.close();notice.current=null;};
    const deliver=batch=>{
      if(!batch||!valid())return;
      const {settings:current}=refs.current;
      setIncoming({...batch,owner});clearTimeout(dismissTimer.current);dismissTimer.current=setTimeout(()=>setIncoming(null),6500);
      if(current.sound&&Date.now()-lastSound.current>=1200){if(playMessageChime(audio.current))lastSound.current=Date.now();}
      if(canDesktopNotify(permission(),current.desktop,document.hidden,document.hasFocus())){
        try{closeNotification();const n=new Notification('VMA SERVICES',{body:batch.label,tag:'crm-message-'+owner,silent:true});notice.current=n;
          n.onclick=()=>{n.close();if(valid()){window.focus();refs.current.onOpen();}};
        }catch{/* Site or OS settings may block notifications; in-app alerts still work. */}
      }
      window.dispatchEvent(new CustomEvent('crm:chat-changed',{detail:{kind:'notification'}}));
    };
    async function poll(){
      if(!valid()||busy||!navigator.onLine||Date.now()-lastPoll<1500)return;
      if(!lease.claim())return;
      busy=true;lastPoll=Date.now();
      try{
        const shared=getSharedAlertCursor(safeStorage,owner);
        // Share a recent baseline between tabs, but don't alert for a previous session's old history.
        if(cursor===null&&shared&&Date.now()-shared.at<60000)cursor=shared.cursor;
        else if(cursor!==null&&shared)cursor=newestCursor(cursor,shared.cursor);
        const after=cursor;
        const data=await api('/message-notifications'+(after!==null?'?after='+encodeURIComponent(after):''),'GET',undefined,controller.signal);
        if(!valid()||typeof data.cursor!=='string')return;
        const commit=()=>{
          if(!valid())return;
          const current=getSharedAlertCursor(safeStorage,owner);
          const previous=after===null?null:newestCursor(after,current?.cursor);
          const batch=newMessageBatch(data,previous);
          cursor=newestCursor(previous,data.cursor);storeAlertCursor(safeStorage,owner,cursor,data.unread);
          setUnreadState({owner,value:data.unread});deliver(batch);
        };
        if(navigator.locks?.request)await navigator.locks.request('crm-message-notify-'+owner,commit);else commit();
        failures=0;
      }catch(e){if(e?.status===403){setIncoming(null);setUnreadState(null);closeNotification();}failures=Math.min(4,failures+1);}
      finally{busy=false;}
    }
    const schedule=()=>{clearTimeout(timer);timer=setTimeout(async()=>{await poll();if(valid())schedule();},failures?Math.min(60000,10000*2**failures):refs.current.connected?25000:8000);};
    const trigger=()=>{clearTimeout(scheduled);scheduled=setTimeout(()=>void poll(),Math.max(100,1500-(Date.now()-lastPoll)));};
    const changed=e=>{if(e.detail?.kind!=='typing'&&e.detail?.kind!=='notification')trigger();};
    const storage=e=>{if(e.key==='crm-message-alert-cursor:'+owner){const shared=getSharedAlertCursor(safeStorage,owner);if(shared&&valid()){setUnreadState({owner,value:shared.unread});if(cursor!==null)cursor=newestCursor(cursor,shared.cursor);}}};
    window.addEventListener('crm:chat-changed',changed);window.addEventListener('online',trigger);window.addEventListener('focus',trigger);window.addEventListener('storage',storage);document.addEventListener('visibilitychange',trigger);
    void poll();schedule();
    return()=>{alive=false;controller.abort();lease.release();clearTimeout(timer);clearTimeout(scheduled);clearTimeout(dismissTimer.current);closeNotification();window.removeEventListener('crm:chat-changed',changed);window.removeEventListener('online',trigger);window.removeEventListener('focus',trigger);window.removeEventListener('storage',storage);document.removeEventListener('visibilitychange',trigger);};
  },[owner,enabled]);
  return {settings,desktopPermission,audioReady,feedback,toggleSound,toggleDesktop,testSound,testDesktop,dismiss,incoming:enabled&&incoming?.owner===owner?incoming:null,unread:enabled&&unreadState?.owner===owner?unreadState.value:null};
}
