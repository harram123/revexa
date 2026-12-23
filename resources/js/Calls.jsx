import {askConfirm} from './popupState';
import React,{createContext,useContext,useEffect,useRef,useState} from 'react';
import {createPortal} from 'react-dom';
import {CallEngine,mediaSupported} from './callEngine';
import Avatar from './Avatar';import {createTabLease} from './tabLease';
import {api} from './api';import {allowed} from './workspacePermissions';
const CallsContext=createContext(null);
export const useCalls=()=>useContext(CallsContext);
export function CallIcon({name,size=20}){
  const paths={phone:<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7l.7 3a2 2 0 0 1-.5 2.1l-1.3 1.3a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.5l3 .7a2 2 0 0 1 1.6 1.9Z"/>,video:<><rect x="2" y="5" width="14" height="14" rx="2"/><path d="m16 10 6-4v12l-6-4"/></>,mic:<><rect x="9" y="2" width="6" height="12" rx="3"/><path d="M5 10v2a7 7 0 0 0 14 0v-2M12 19v3m-4 0h8"/></>,micOff:<><path d="m3 3 18 18M9 9v3a3 3 0 0 0 5 2m1-4V5a3 3 0 0 0-5.5-1.7M5 10v2a7 7 0 0 0 12 5m2-5v-2M12 19v3m-4 0h8"/></>,videoOff:<><path d="m3 3 18 18M2 9v8a2 2 0 0 0 2 2h12M6 5h8a2 2 0 0 1 2 2v3l6-4v12l-3-2"/></>,close:<path d="m6 6 12 12M18 6 6 18"/>,end:<path d="M3 15a2 2 0 0 1-2-2v-2a2 2 0 0 1 .6-1.4 17 17 0 0 1 20.8 0A2 2 0 0 1 23 11v2a2 2 0 0 1-2 2h-3a2 2 0 0 1-2-2v-1a12 12 0 0 0-8 0v1a2 2 0 0 1-2 2Z"/>};
  return <svg viewBox="0 0 24 24" width={size} height={size} fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">{paths[name]}</svg>;
}
export function CallProvider({user,connected,children}){
  const engine=useRef(null),[view,setView]=useState({phase:'idle'});
  const voice=allowed(user,'calls.voice'),video=allowed(user,'calls.video');
  const allowDiscovery=useRef(voice||video);allowDiscovery.current=voice||video;
  useEffect(()=>{
    if(!(voice||video)||!globalThis.crypto?.getRandomValues){setView({phase:'idle'});return;}
    const lease=createTabLease('call',user.id);const e=new CallEngine(api,setView,{connected,canDiscover:()=>allowDiscovery.current&&lease.claim()});engine.current=e;e.startPolling();
    const wake=()=>e.wake();window.addEventListener('crm:call-changed',wake);window.addEventListener('online',wake);document.addEventListener('visibilitychange',wake);
    return()=>{engine.current=null;window.removeEventListener('crm:call-changed',wake);window.removeEventListener('online',wake);document.removeEventListener('visibilitychange',wake);lease.release();e.dispose()};
  },[user.id,voice,video]);
  useEffect(()=>{engine.current?.setConnected(connected)},[connected]);
  useEffect(()=>{if(view.call&&!(view.call.kind==='video'?video:voice))engine.current?.end('Calling permission was removed.');},[voice,video,view.call?.id]);
  const start=(peer,kind)=>{if(kind==='video'?video:voice)engine.current?.start(peer,kind)};
  const active=!['idle','notice'].includes(view.phase);
  return <CallsContext.Provider value={{start,active,supported:mediaSupported()}}>{children}<CallOverlay view={view} engine={engine}/></CallsContext.Provider>;
}
function Media({stream,local=false,video=false,onBlocked,mediaRef}){
  const ownRef=useRef(null),ref=mediaRef||ownRef;
  useEffect(()=>{const el=ref.current;if(!el)return;el.srcObject=stream||null;if(stream)el.play().catch(()=>{if(!local)onBlocked?.()});return()=>{el.srcObject=null}},[stream,local]);
  return <video ref={ref} autoPlay playsInline muted={local} className={local?'crm-call-local':video?'crm-call-remote':'crm-call-audio'} aria-label={local?'Your camera preview':'Remote call media'}/>;
}
function Duration({start}){
  const [now,setNow]=useState(Date.now());useEffect(()=>{if(!start)return;setNow(Date.now());const t=setInterval(()=>setNow(Date.now()),1000);return()=>clearInterval(t)},[start]);
  const sec=Math.max(0,Math.floor((now-start)/1000));return `${Math.floor(sec/60).toString().padStart(2,'0')}:${(sec%60).toString().padStart(2,'0')}`;
}
function CallOverlay({view,engine}){
  const [blocked,setBlocked]=useState(false),[minimized,setMinimized]=useState(false);const remoteRef=useRef(null);
  const call=view.call;const phase=view.phase;
  useEffect(()=>{
    if(phase!=='incoming'||!call)return;let notification=null,ctx=null,timer=null;
    if(globalThis.Notification?.permission==='granted'&&document.hidden){try{notification=new Notification('Incoming VMA SERVICES '+call.kind+' call',{body:call.peer?.name||'Team member',tag:'crm-call-'+call.id});notification.onclick=()=>window.focus();}catch{}}
    try{const Audio=window.AudioContext||window.webkitAudioContext;if(Audio){ctx=new Audio();const ring=()=>{if(ctx.state!=='running')return;const osc=ctx.createOscillator(),g=ctx.createGain();osc.type='sine';osc.frequency.value=520;g.gain.setValueAtTime(.07,ctx.currentTime);g.gain.exponentialRampToValueAtTime(.001,ctx.currentTime+.32);osc.connect(g);g.connect(ctx.destination);osc.start();osc.stop(ctx.currentTime+.34);};ctx.resume().then(ring).catch(()=>{});timer=setInterval(ring,1500)}}catch{}
    return()=>{clearInterval(timer);notification?.close();ctx?.close().catch(()=>{});};
  },[phase,call?.id]);const video=call?.kind==='video';const action=engine.current;
  useEffect(()=>{setBlocked(false);setMinimized(false)},[call?.id]);
  useEffect(()=>{if(phase==='incoming'||phase==='preparing'||phase==='notice')setMinimized(false)},[phase]);
  if(phase==='idle')return null;
  if(phase==='notice')return createPortal(<div className="crm-call-toast" role="status"><span>{view.message}</span><button type="button" aria-label="Dismiss call notification" onClick={()=>action?.dismiss()}><CallIcon name="close" size={17}/></button></div>,document.body);
  if(!call)return null;
  const incoming=phase==='incoming',preparing=phase==='preparing',ringing=phase==='ringing';
  const controls=['connecting','connected','reconnecting'].includes(phase);
  const phaseText={incoming:`Incoming ${video?'video':'voice'} call`,preparing:'Waiting for media permission…',ringing:'Ringing…',connecting:'Connecting securely…',connected:'Connected',reconnecting:'Reconnecting…'}[phase];
  return createPortal(<div className={'crm-call-layer '+(minimized?'is-minimized':'')} role="region" aria-label={video?'Video call':'Voice call'}>
    <section className={'crm-call-card '+(video?'is-video':'')}>
      <div className="crm-call-top"><span><CallIcon name={video?'video':'phone'} size={18}/> {video?'Video call':'Voice call'}</span><div className="crm-call-top-actions">{controls&&<button className="crm-call-mini" type="button" onClick={()=>setMinimized(x=>!x)}>{minimized?'Expand':'Minimize'}</button>}<button className="crm-menu-close" type="button" title={incoming?'Decline call':controls?'End call':'Cancel call'} aria-label={incoming?'Decline call':controls?'End call':'Cancel call'} onClick={async()=>{if(await askConfirm(incoming?'Decline this incoming call?':controls?'End this call?':'Cancel this call?',{confirmLabel:incoming?'Decline':controls?'End call':'Cancel call'})){if(!action||engine.current!==action||action.view?.call?.id!==call.id)return;if(incoming)action?.decline();else action?.end(controls?'Call ended.':'Call cancelled.')}}}><CallIcon name="close" size={17}/></button></div></div>
      <div className="crm-call-stage">
        <Media mediaRef={remoteRef} stream={view.remote} video={video&&!minimized} onBlocked={()=>setBlocked(true)}/>
        {(!video||!view.remote||minimized)&&<div className="crm-call-person"><Avatar u={call.peer} className="crm-call-avatar" eager/><h2>{call.peer?.name||'Team member'}</h2><p>{phaseText}{view.connectedAt&&phase==='connected'?' · ':''}{view.connectedAt&&phase==='connected'&&<Duration start={view.connectedAt}/>}</p></div>}
        {video&&view.remote&&!minimized&&<div className="crm-call-video-label">{call.peer?.name} · {phaseText}{view.connectedAt&&<> · <Duration start={view.connectedAt}/></>}</div>}
        {video&&view.local&&!minimized&&!view.cameraOff&&<Media stream={view.local} local video/>}
      </div>
      {view.message&&<p className="crm-call-message" role="status">{view.message}</p>}
      {blocked&&view.remote&&<button className="crm-call-audio-enable" type="button" onClick={()=>{remoteRef.current?.play().then(()=>setBlocked(false)).catch(()=>setBlocked(true))}}>Enable call audio</button>}
      <div className="crm-call-controls">
        {incoming?<><button className="crm-call-control danger" type="button" onClick={()=>action?.decline()}><CallIcon name="end"/><span>Decline</span></button><button className="crm-call-control accept" type="button" onClick={()=>action?.accept()}><CallIcon name={video?'video':'phone'}/><span>Accept</span></button></>:<>
          {(view.local||controls)&&<button type="button" className={'crm-call-control '+(view.muted?'is-off':'')} aria-pressed={!!view.muted} onClick={()=>action?.mute()}><CallIcon name={view.muted?'micOff':'mic'}/><span>{view.muted?'Unmute':'Mute'}</span></button>}
          {video&&view.local&&<button type="button" className={'crm-call-control '+(view.cameraOff?'is-off':'')} aria-pressed={!!view.cameraOff} onClick={()=>action?.camera()}><CallIcon name={view.cameraOff?'videoOff':'video'}/><span>{view.cameraOff?'Camera on':'Camera off'}</span></button>}
          <button type="button" className="crm-call-control danger" onClick={()=>action?.end(preparing||ringing?'Call cancelled.':'Call ended.')}><CallIcon name="end"/><span>{preparing||ringing?'Cancel':'End call'}</span></button>
        </>}
      </div>
      <div className="crm-call-foot">{incoming?'Your microphone and camera remain off until you accept.':'Private one-to-one call · No recording'}</div>
    </section>
  </div>,document.body);
}
