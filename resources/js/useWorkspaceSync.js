import {useEffect,useState} from 'react';
import Echo from 'laravel-echo';
import {api,authorizeChannel} from './api';
import {createTabLease} from './tabLease';

export function useWorkspaceSync(user){
  const [stats,setStats]=useState({}),[connected,setConnected]=useState(false),[error,setError]=useState('');
  useEffect(()=>{
    setStats({});setConnected(false);setError('');if(!user?.id)return;
    let alive=true,echo,subscribed=false,busy=false,timer,lastBeat=0,lastLoad=0,manualQueued=false,retryAt=0;
    const controller=new AbortController();
    const heartbeatLease=createTabLease('workspace-heartbeat',user.id,40000);
    const refresh=async(force=false,manual=false)=>{
      if(!alive||document.hidden||!navigator.onLine||Date.now()<retryAt)return;
      if(busy){if(manual)manualQueued=true;return;}
      if(!force&&Date.now()-lastLoad<2000)return;
      busy=true;lastLoad=Date.now();
      try{
        const heartbeat=Date.now()-lastBeat>=28000&&heartbeatLease.claim();
        const next=await api('/workspace/sync','POST',{heartbeat,refresh:manual},controller.signal);if(heartbeat)lastBeat=Date.now();if(alive){setStats(next);setError('')}
      }catch(e){if(e.status===429)retryAt=Date.now()+(e.retryAfterMs??30000);if(alive&&e.name!=='AbortError')setError(e.message)}finally{busy=false;if(manualQueued&&alive){manualQueued=false;refresh(true,true)}}
    };
    const changed=event=>{if(!alive)return;if(event?.kind==='call'){window.dispatchEvent(new CustomEvent('crm:call-changed'));return;}window.dispatchEvent(new CustomEvent('crm:chat-changed',{detail:event}));if(event?.kind!=='typing'){clearTimeout(timer);timer=setTimeout(()=>refresh(),Math.max(200,2000-(Date.now()-lastLoad)))}};
    const manualRefresh=()=>refresh(true,true);
    const visible=()=>{if(document.hidden){heartbeatLease.release();return;}refresh(true);changed({kind:'resume'})};
    try{
      const key=import.meta.env.VITE_REVERB_APP_KEY;
      const host=import.meta.env.VITE_REVERB_HOST||location.hostname;
      const local=['localhost','127.0.0.1','0.0.0.0'].includes(host);
      if(key&&(!local||['localhost','127.0.0.1'].includes(location.hostname))){
        const secure=location.protocol==='https:'||import.meta.env.VITE_REVERB_SCHEME==='https';
        const port=Number(import.meta.env.VITE_REVERB_PORT||(secure?443:8080));
        echo=new Echo({broadcaster:'reverb',key,wsHost:host,wsPort:port,wssPort:port,forceTLS:secure,enabledTransports:secure?['wss']:['ws','wss'],authorizer:channel=>({authorize:(socketId,callback)=>authorizeChannel(socketId,channel.name).then(data=>callback(null,data)).catch(err=>callback(err,null))})});
        const channel=echo.private('users.'+user.id);
        channel.subscribed(()=>{if(alive){subscribed=true;setConnected(true);changed({kind:'resume'})}}).error(()=>{if(alive){subscribed=false;setConnected(false)}}).listen('.chat.changed',changed);
        echo.connector.pusher.connection.bind('state_change',s=>{if(alive&&s.current!=='connected'){subscribed=false;setConnected(false)}});
      }
    }catch{setConnected(false)}
    refresh(true);
    const interval=setInterval(()=>refresh(),30000+Math.floor(Math.random()*3000));
    document.addEventListener('visibilitychange',visible);window.addEventListener('online',visible);window.addEventListener('crm:refresh-workspace',manualRefresh);
    return()=>{alive=false;heartbeatLease.release();controller.abort();clearTimeout(timer);clearInterval(interval);document.removeEventListener('visibilitychange',visible);window.removeEventListener('online',visible);window.removeEventListener('crm:refresh-workspace',manualRefresh);echo?.disconnect()};
  },[user?.id]);
  return {stats,connected,error};
}
