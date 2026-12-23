const isOpen=c=>c&&['ringing','accepted'].includes(c.state);
const terminalText={failed:'Call media connection failed.',declined:'Call declined.',missed:'No answer. Call missed.',expired:'Call expired or the other device disconnected.',ended:'Call ended.'};
const stopStream=s=>s?.getTracks().forEach(t=>t.stop());
const errText=e=>e?.name==='NotAllowedError'?'Camera or microphone permission was denied. Allow access in browser settings.':e?.name==='NotFoundError'?'No required microphone or camera was found.':e?.name==='NotReadableError'?'Camera or microphone is busy or unavailable.':e?.message||'Unable to connect the call.';
export function mediaSupported(){return !!(globalThis.isSecureContext&&globalThis.navigator?.mediaDevices?.getUserMedia&&globalThis.RTCPeerConnection&&globalThis.crypto?.getRandomValues&&globalThis.crypto?.randomUUID)}
function deviceKey(){return [...crypto.getRandomValues(new Uint8Array(32))].map(x=>x.toString(16).padStart(2,'0')).join('')}
// SDP is a line-based protocol; a missing final CRLF makes Chromium reject it.
// Preserve all attribute content, including SSRC/MSID and ICE credentials.
export function completeSdp(sdp){
  if(typeof sdp!=='string'||!sdp.startsWith('v=0')||sdp.includes('\0'))throw Error('Invalid call session description. Please start a new call.');
  const normalized=sdp.replace(/\r\n|\r|\n/g,'\r\n');
  return normalized.endsWith('\r\n')?normalized:normalized+'\r\n';
}
export async function gatherDescription(pc,description,timeout=12000){
  await pc.setLocalDescription(description);
  if(pc.iceGatheringState!=='complete')await new Promise(resolve=>{
    let timer;const done=()=>{clearTimeout(timer);pc.removeEventListener('icegatheringstatechange',changed);resolve()};
    const changed=()=>{if(pc.iceGatheringState==='complete')done()};
    pc.addEventListener('icegatheringstatechange',changed);timer=setTimeout(done,timeout);changed();
  });
  if(!pc.localDescription?.sdp)throw Error('Could not prepare the network connection.');
  return completeSdp(pc.localDescription.sdp);
}
export class CallEngine {
  constructor(api,onChange,{connected=false,canDiscover=()=>true}={}){
    this.api=api;this.onChange=onChange;this.canDiscover=canDiscover;this.connected=connected;this.device=deviceKey();this.alive=false;this.polling=false;this.pending=false;this.session=null;this.current=null;this.timer=null;this.terminalTimer=null;this.dismissed=null;this.lastContact=0;this.pollFailures=0;
    this.view={phase:'idle',call:null,local:null,remote:null,muted:false,cameraOff:false,message:'',connectedAt:null};
    this.wake=this.wake.bind(this);this.poll=this.poll.bind(this);
  }
  emit(patch){this.view={...this.view,...patch};if(this.alive)this.onChange(this.view)}
  startPolling(){this.alive=true;this.wake()}
  setConnected(value){this.connected=value;this.wake()}
  interval(){const base=this.session||this.current?2000:globalThis.document?.hidden?20000:this.connected?15000:10000;return Math.min(30000,base*2**Math.min(this.pollFailures,3))}
  schedule(ms=this.interval()){clearTimeout(this.timer);if(this.alive)this.timer=setTimeout(this.poll,ms)}
  wake(){if(this.alive&&!this.polling&&!this.pending)this.schedule(0)}
  async request(path,body){return this.api('/calls'+path,'POST',{device:this.device,...body})}
  async action(id,action,sdp,generation=this.session?.generation||0){return this.request('/'+id+'/action',{action,generation,...(sdp?{sdp}:{})})}
  valid(s){return this.alive&&this.session===s&&!s.closed}
  release(s=this.session){
    if(!s)return;s.closed=true;clearTimeout(s.connectTimer);clearTimeout(s.disconnectTimer);
    if(s.pc){s.pc.ontrack=null;s.pc.onconnectionstatechange=null;s.pc.oniceconnectionstatechange=null;try{s.pc.close()}catch{}}
    stopStream(s.local);stopStream(s.remote);if(this.session===s)this.session=null;
  }
  reset(message=''){
    this.release();this.current=null;this.pending=false;this.lastContact=0;this.pollFailures=0;
    clearTimeout(this.terminalTimer);this.emit({phase:message?'notice':'idle',call:null,local:null,remote:null,muted:false,cameraOff:false,message,connectedAt:null});
    if(message&&this.alive)this.terminalTimer=setTimeout(()=>{if(this.view.phase==='notice')this.emit({phase:'idle',message:''})},7000);
  }
  dismiss(){if(this.view.phase==='notice')this.reset()}
  async prepare(s){
    if(!mediaSupported())throw Error('Calls require HTTPS (or localhost) and a browser with camera and microphone support.');
    const stream=await navigator.mediaDevices.getUserMedia({audio:{echoCancellation:true,noiseSuppression:true},video:s.kind==='video'?{width:{ideal:640},height:{ideal:480},frameRate:{ideal:24,max:30}}:false});
    if(!this.valid(s)){stopStream(stream);return false;}s.local=stream;this.emit({local:stream});
    const config=await this.api('/calls/ice');if(!this.valid(s))return false;
    s.iceServers=Array.isArray(config.iceServers)?config.iceServers:[];return true;
  }
  async start(peer,kind){
    if(!this.alive||this.pending||this.session||isOpen(this.current))return;
    if(!mediaSupported()){this.reset('Calls require HTTPS (or localhost) and a browser with camera and microphone support.');return}
    clearTimeout(this.terminalTimer);this.pending=true;this.dismissed=null;
    const s={id:crypto.randomUUID(),peer,kind,incoming:false,started:false,closed:false};this.session=s;
    this.emit({phase:'preparing',call:{id:s.id,peer,kind,incoming:false},message:'',local:null,remote:null,muted:false,cameraOff:false,connectedAt:null});
    try{
      if(!await this.prepare(s))return;
      s.started=true;const {call}=await this.request('/start',{id:s.id,peer_id:peer.id,kind});
      if(!this.valid(s)){if(this.alive&&call?.owned&&isOpen(call))this.action(s.id,'end').catch(()=>{});return;}
      this.current=call;this.lastContact=Date.now();this.emit({phase:'ringing',call});
    }catch(e){if(this.valid(s)){this.reset(errText(e));if(s.started)this.action(s.id,'end').catch(()=>{});}}
    finally{if(this.session===s||!this.session){this.pending=false;this.wake()}}
  }
  async accept(){
    const c=this.current;if(this.pending||this.session||!c?.incoming||c.state!=='ringing')return;
    if(!mediaSupported()){this.emit({message:'Calls require HTTPS and a supported browser. You can decline this call.'});return}
    this.pending=true;const s={id:c.id,kind:c.kind,peer:c.peer,incoming:true,started:false,closed:false};this.session=s;
    this.emit({phase:'preparing',message:''});
    try{
      if(!await this.prepare(s))return;
      s.started=true;const {call}=await this.action(s.id,'accept');
      if(!this.valid(s)){if(this.alive&&call?.owned&&isOpen(call))this.action(s.id,'end').catch(()=>{});return;}
      if(!call||call.state!=='accepted'||!call.owned)throw Error('The call is no longer available.');
      this.current=call;this.lastContact=Date.now();this.emit({phase:'connecting',call});this.negotiate(s,call);
    }catch(e){if(this.valid(s)){this.release(s);if(s.started){this.reset(errText(e));this.action(s.id,'end').catch(()=>{});}else{this.emit({phase:'incoming',local:null,message:errText(e)});}}}
    finally{if(this.session===s||!this.session){this.pending=false;this.wake()}}
  }
  async decline(){
    const c=this.current;if(!c?.incoming||c.state!=='ringing'||this.pending)return;
    this.pending=true;try{await this.action(c.id,'decline');this.dismissed=c.id;this.reset('Call declined.');}catch(e){this.emit({message:errText(e)})}finally{this.pending=false;this.wake()}
  }
  end(message='Call ended.',failed=false){
    const s=this.session,c=this.current;if(!s&&!c){this.reset();return;}
    const id=s?.id||c?.id,generation=s?.generation||0;this.dismissed=id;const shouldEnd=s?.started||c?.owned;
    this.reset(message);
    // Stop local media immediately, even if the network request fails. Server expiry is the fallback.
    if(shouldEnd)this.action(id,failed?'fail':'end',undefined,generation).catch(()=>{});this.wake();
  }
  mute(){const s=this.session;if(!s?.local)return;const muted=!this.view.muted;s.local.getAudioTracks().forEach(t=>t.enabled=!muted);this.emit({muted})}
  camera(){const s=this.session;if(!s?.local||s.kind!=='video')return;const cameraOff=!this.view.cameraOff;s.local.getVideoTracks().forEach(t=>t.enabled=!cameraOff);this.emit({cameraOff})}
  async restart(s){
    if(!this.valid(s)||s.restarting)return;s.restarting=true;
    this.emit({phase:'reconnecting',message:'Reconnecting media…'});
    try{const result=await this.action(s.id,'restart',undefined,s.generation||0);if(this.valid(s)&&result.call?.state==='accepted'){this.current=result.call;this.negotiate(s,result.call);}}
    catch(e){if(this.valid(s))this.end('Media connection failed. Check network or TURN configuration.',true);}
    finally{s.restarting=false;}
  }
  rotate(s,generation){
    if(s.pc){s.pc.ontrack=null;s.pc.onconnectionstatechange=null;s.pc.oniceconnectionstatechange=null;try{s.pc.close()}catch{}}
    clearTimeout(s.connectTimer);clearTimeout(s.disconnectTimer);s.disconnectTimer=null;
    stopStream(s.remote);Object.assign(s,{pc:null,remote:null,generation,offerSdp:null,answerSdp:null,offerSent:false,answerSent:false,remoteSet:false,reported:false});this.emit({phase:'reconnecting',remote:null,message:'Negotiating a fresh network connection…'});
  }
  reportConnected(s){
    if(s.reported||!this.valid(s))return;
    s.reported=true;const generation=s.generation||0;this.action(s.id,'connected',undefined,generation).catch(()=>{if(this.valid(s)&&generation===(s.generation||0))s.reported=false;});
  }
  setup(s){
    if(s.pc)return s.pc;
    const pc=new RTCPeerConnection({iceServers:s.iceServers||[]});s.pc=pc;s.remote=new MediaStream();
    for(const track of s.local.getTracks())pc.addTrack(track,s.local);
    pc.ontrack=e=>{if(!this.valid(s))return;if(!s.remote.getTracks().some(t=>t.id===e.track.id))s.remote.addTrack(e.track);this.emit({remote:s.remote})};
    const state=()=>{
      if(!this.valid(s))return;
      const value=pc.connectionState,ice=pc.iceConnectionState;
      if(value==='connected'||(!value&&['connected','completed'].includes(ice))){clearTimeout(s.connectTimer);clearTimeout(s.disconnectTimer);s.disconnectTimer=null;this.emit({phase:'connected',connectedAt:this.view.connectedAt||Date.now(),message:''});this.reportConnected(s)}
      else if(value==='failed'||ice==='failed'){this.restart(s);}
      else if(value==='disconnected'||ice==='disconnected'){if(!s.disconnectTimer){this.emit({phase:'reconnecting',message:'Connection interrupted…'});s.disconnectTimer=setTimeout(()=>{if(this.valid(s))this.restart(s)},15000)}}
    };
    pc.onconnectionstatechange=state;pc.oniceconnectionstatechange=state;
    s.connectTimer=setTimeout(()=>{if(this.valid(s)&&this.view.phase!=='connected')this.restart(s)},45000);
    return pc;
  }
  async negotiate(s,c){
    if(!this.valid(s)||s.negotiating||c.state!=='accepted'||!c.owned)return;
    const generation=Number(c.generation||0);if(generation<(s.generation||0))return;if(generation>(s.generation||0))this.rotate(s,generation);
    if(this.view.phase==='ringing')this.emit({phase:'connecting'});
    s.negotiating=true;
    try{
      const pc=this.setup(s);
      if(!s.incoming&&!s.offerSent){
        s.offerSdp=s.offerSdp||await gatherDescription(pc,await pc.createOffer());if(!this.valid(s))return;
        const result=await this.action(s.id,'offer',s.offerSdp,generation);if(!this.valid(s))return;if(result.call?.state!=='accepted')throw Error('The call ended before it connected.');if(Number(result.call.generation||0)!==generation)return;s.offerSent=true;
      }
      if(s.incoming&&c.offer&&!s.answerSent){
        if(!s.answerSdp){await pc.setRemoteDescription({type:'offer',sdp:completeSdp(c.offer)});s.answerSdp=await gatherDescription(pc,await pc.createAnswer());}if(!this.valid(s))return;
        const result=await this.action(s.id,'answer',s.answerSdp,generation);if(!this.valid(s))return;if(result.call?.state!=='accepted')throw Error('The call ended before it connected.');if(Number(result.call.generation||0)!==generation)return;s.answerSent=true;
      }
      if(!s.incoming&&s.offerSent&&c.answer&&!s.remoteSet){await pc.setRemoteDescription({type:'answer',sdp:completeSdp(c.answer)});s.remoteSet=true;}
    }catch(e){if(this.valid(s)){if(e instanceof TypeError||e.name==='TimeoutError'||e.name==='AbortError'){this.emit({message:'Retrying call signaling…'})}else this.end(errText(e),true);}}
    finally{s.negotiating=false;}
  }
  async poll(){
    if(!this.alive||this.polling||this.pending){this.schedule();return;}
    if(this.session?.started&&this.lastContact&&Date.now()-this.lastContact>75000){this.end('Call signaling was lost. Please reconnect and try again.');this.schedule();return;}
    if(globalThis.navigator?.onLine===false){this.schedule();return;}
    if(!this.session&&!this.current&&!this.canDiscover()){this.schedule();return;}
    this.polling=true;const previous=this.session,old=this.current;
    try{
      const {call:c}=await this.request('/poll',{id:previous?.id||old?.id||null});
      if(!this.alive||this.pending||previous!==this.session||old!==this.current)return;
      this.lastContact=Date.now();this.pollFailures=0;
      if(!c||!isOpen(c)){
        if(previous||old)this.reset(c?terminalText[c.state]||'Call ended.':'Call is no longer available.');
      }else if(c.id===this.dismissed){this.current=null;}
      else if(previous){
        if(c.id!==previous.id||!c.owned){this.reset('Call is active on another device or is no longer available.');}
        else{this.current=c;this.emit({call:c});if(c.state==='accepted'){this.negotiate(previous,c);if(this.view.phase==='connected'&&(previous.generation||0)===Number(c.generation||0))this.reportConnected(previous);}}
      }else if(c.incoming&&c.state==='ringing'){
        this.current=c;this.emit({phase:'incoming',call:c,message:this.view.phase==='incoming'?this.view.message:''});
      }else{this.current=null;this.emit({phase:'idle',call:null,message:''});}
    }catch(e){if(this.alive&&previous===this.session){this.pollFailures=Math.min(5,this.pollFailures+1);if([401,403,409].includes(e.status)){this.reset('Call session ended.');}else if(this.session){this.emit({message:'Signaling connection interrupted. Retrying…'});}}}
    finally{this.polling=false;this.schedule();}
  }
  dispose(){this.alive=false;clearTimeout(this.timer);clearTimeout(this.terminalTimer);this.release();this.current=null;}
}
