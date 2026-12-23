// Bounded, account-scoped outgoing queue. No text or File objects are written to disk.
// The existing explicitly opted-in IndexedDB offline outbox is separate.
export const MAX_OUTGOING=25;
const MAX_FILE=2*1024*1024, MAX_ACKNOWLEDGED=40, MAX_ATTEMPTS=3;
const pending=r=>r.status!=='sent';
const same=(a,b)=>String(a)===String(b);
const retryable=e=>e instanceof TypeError||['TimeoutError','AbortError','NetworkError'].includes(e?.name)||e?.status===408||e?.status===429||e?.status>=500;

export class SendQueue {
  constructor({send,isOnline=()=>navigator.onLine,sessionMatches=()=>true,onSent=()=>{},now=()=>Date.now(),schedule=(fn,ms)=>setTimeout(fn,ms),unschedule=t=>clearTimeout(t)}){
    Object.assign(this,{send,isOnline,sessionMatches,onSent,now,schedule,unschedule});
    this.owner=null;this.permissions={send:false,upload:false};this.rows=[];this.listeners=new Set();this.active=null;this.timer=null;
  }
  subscribe=fn=>{this.listeners.add(fn);return()=>this.listeners.delete(fn)};
  snapshot=()=>this.rows;
  emit(rows){this.rows=rows;for(const fn of this.listeners)fn()}
  configure(owner,permissions={send:false,upload:false}){
    if(!same(this.owner,owner))this.clear();
    this.owner=owner??null;this.permissions=permissions;
    if(this.owner!==null)this.kick();
  }
  clear(){
    this.owner=null;this.permissions={send:false,upload:false};
    if(this.timer!==null)this.unschedule(this.timer);this.timer=null;
    const active=this.active;this.active=null;active?.controller.abort();this.emit([]);
  }
  hasUnsent(owner=this.owner){return same(this.owner,owner)&&this.rows.some(pending)}
  find(clientId){return this.rows.find(r=>r.clientId===clientId)}
  update(clientId,patch){this.emit(this.rows.map(r=>r.clientId===clientId?{...r,...patch}:r))}
  add({owner,peer,clientId,body='',file=null,reply=null}){
    if(this.owner===null||!same(this.owner,owner)||!this.sessionMatches(owner))throw Error('Your session changed. Sign in again.');
    if(!this.permissions.send||(file&&!this.permissions.upload))throw Error('Sending permission is unavailable.');
    if(!body.trim()&&!file)throw Error('Enter a message or select a file.');
    if(body.length>10000||(file&&(file.size>MAX_FILE||file.size===0)))throw Error('Message or attachment exceeds the allowed limit.');
    if(this.rows.filter(pending).length>=MAX_OUTGOING)throw Error('Message queue is full (25). Wait for delivery or remove a failed message. Your draft is unchanged.');
    if(this.find(clientId))throw Error('This message is already queued.');
    const row={owner,peer,clientId,body,file,reply,created:this.now(),status:'queued',attempts:0,progress:null,error:'',notBefore:0};
    this.emit([...this.rows,row]);this.kick();return row;
  }
  retry(owner,clientId){
    const row=this.find(clientId);if(!row||!same(owner,this.owner)||row.status!=='failed')return false;
    this.update(clientId,{status:'queued',attempts:0,error:'',progress:null,notBefore:0});this.kick();return true;
  }
  discard(owner,clientId){
    const row=this.find(clientId);if(!row||!same(owner,this.owner)||this.active?.clientId===clientId||row.status==='sent')return false;
    this.emit(this.rows.filter(r=>r.clientId!==clientId));this.kick();return true;
  }
  // An authoritative history response may arrive before the POST response.
  observe(owner,peer,messages){
    if(!same(owner,this.owner))return;
    const matches=new Map(messages.filter(m=>same(m.sender_id,owner)&&same(m.recipient_id,peer)&&m.client_id).map(m=>[m.client_id,m]));
    let changed=false;const next=this.rows.map(r=>{
      const m=matches.get(r.clientId);if(!m||!same(r.peer,peer)||r.status==='sent')return r;
      changed=true;return this.ack(r,m);
    });if(changed){this.emit(this.trim(next));this.kick()}
  }
  ack(row,message){return {...row,status:'sent',body:'',file:null,reply:null,error:'',progress:null,notBefore:0,message}}
  trim(rows){const completed=rows.filter(r=>r.status==='sent');const retain=new Set(completed.slice(-MAX_ACKNOWLEDGED).map(r=>r.clientId));return rows.filter(r=>pending(r)||retain.has(r.clientId))}
  kick(){
    if(this.timer!==null){this.unschedule(this.timer);this.timer=null}
    if(this.active||this.owner===null||!this.sessionMatches(this.owner))return;
    const row=this.rows.find(r=>['queued','retrying','offline'].includes(r.status));if(!row)return;
    // Permission checks also apply to each delayed/retried message.
    if(!this.permissions.send||(row.file&&!this.permissions.upload)){
      this.update(row.clientId,{status:'failed',error:'Sending or upload permission is no longer available.'});this.kick();return;
    }
    if(!this.isOnline()){if(row.status!=='offline')this.update(row.clientId,{status:'offline',progress:null});return}
    const wait=row.notBefore-this.now();if(wait>0){this.timer=this.schedule(()=>{this.timer=null;this.kick()},wait);return}
    // Start network work after the UI has accepted the job. Only one POST at a time.
    const controller=new AbortController(),job={owner:row.owner,clientId:row.clientId,controller};this.active=job;
    this.update(row.clientId,{status:'sending',attempts:row.attempts+1,progress:row.file?0:null,error:''});
    const current=()=>this.active===job&&same(this.owner,job.owner);
    Promise.resolve().then(()=>{
      if(!current()||!this.sessionMatches(job.owner))throw Object.assign(Error('Session changed.'),{status:401});
      return this.send(row,controller.signal,progress=>{if(current()&&this.find(row.clientId)?.status==='sending')this.update(row.clientId,{progress:Math.max(0,Math.min(100,progress))})});
    }).then(message=>{
      if(!current())return;
      if(!message||!Number.isSafeInteger(Number(message.id))||Number(message.id)<=0||message.client_id!==row.clientId||!same(message.sender_id,row.owner)||!same(message.recipient_id,row.peer))throw Error('The server response could not be confirmed. Retry safely with the same message ID.');
      const latest=this.find(row.clientId);if(latest&&latest.status!=='sent'){this.emit(this.trim(this.rows.map(r=>r.clientId===row.clientId?this.ack(r,message):r)));try{this.onSent(message)}catch{}}
    }).catch(e=>{
      if(!current())return;
      const latest=this.find(row.clientId);if(!latest||latest.status==='sent')return;
      if(!this.sessionMatches(job.owner)){this.clear();return}
      if(!this.isOnline()&&retryable(e)){this.update(row.clientId,{status:'offline',attempts:Math.max(0,latest.attempts-1),progress:null,notBefore:0,error:''});return}
      if(retryable(e)&&latest.attempts<MAX_ATTEMPTS){this.update(row.clientId,{status:'retrying',progress:null,error:'',notBefore:this.now()+(e.status===429?60000:700*2**(latest.attempts-1))});return}
      this.update(row.clientId,{status:'failed',progress:null,error:String(e?.message||'Message could not be sent.').slice(0,300)});
    }).finally(()=>{if(current()){this.active=null;this.kick()}});
  }
}

// Keep optimistic rows out of the server's 40-message cursor/receipt protocol.
// A real server row with the same client UUID always wins, including if its receipt is newer.
export function outgoingForView(rows,owner,peer,view){
  const seen=new Set(view.messages.filter(m=>same(m.sender_id,owner)&&m.client_id).map(m=>m.client_id));
  return rows.filter(r=>same(r.owner,owner)&&same(r.peer,peer)&&!seen.has(r.clientId)&&
    (r.status!=='sent'||Number(r.message.id)>Number(view.latest_id||0)));
}
