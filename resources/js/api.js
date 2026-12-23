import {beginRead,clearReadSnapshots,forgetRead,finishRead,receiveRead,peekReadSnapshot} from './incrementalRead.js';
let csrf=document.querySelector('meta[name="csrf-token"]')?.content||'';
let currentUser=null, generation=0, recovery=null, permissionScope=null, accountScope=null;
const sharedReads=new Map();
export const getCsrf=()=>csrf;
export const getUserId=()=>currentUser;
export const peekRead=path=>peekReadSnapshot(path,currentUser);
const scopeOf=permissions=>permissions&&typeof permissions==='object'?JSON.stringify(Object.entries(permissions).sort(([a],[b])=>a.localeCompare(b))):null;
function observePermissions(permissions){const next=scopeOf(permissions);if(next===null)return;if(permissionScope!==null&&permissionScope!==next){sharedReads.clear();clearReadSnapshots();}permissionScope=next;}
function resetReadScope(){permissionScope=null;accountScope=null;sharedReads.clear();clearReadSnapshots();}
function accept(v){if(v?.csrf)csrf=v.csrf;if(Object.prototype.hasOwnProperty.call(v||{},'user')){const id=v.user?.id??null;if(id!==currentUser){currentUser=id;generation++;resetReadScope()}if(v.user){const next=JSON.stringify([v.user.role,v.user.department]);if(accountScope!==null&&accountScope!==next){sharedReads.clear();clearReadSnapshots();}accountScope=next;observePermissions(v.permissions)}}return v}
function loggedOut(message){if(currentUser!==null){currentUser=null;generation++;resetReadScope();}window.dispatchEvent(new CustomEvent('crm:logout',{detail:message||'Your session ended. Please sign in again.'}));}
function xhrRequest(url,options,progress){return new Promise((resolve,reject)=>{
  const xhr=new XMLHttpRequest(),signal=options.signal;
  if(signal?.aborted){reject(signal.reason||new DOMException('Aborted','AbortError'));return}
  const abort=()=>xhr.abort();const cleanup=()=>signal?.removeEventListener('abort',abort);
  xhr.open(options.method,url,true);xhr.withCredentials=true;xhr.timeout=30000;
  Object.entries(options.headers).forEach(([k,v])=>xhr.setRequestHeader(k,v));
  xhr.upload.onprogress=e=>{if(e.lengthComputable)progress(Math.round(e.loaded/e.total*100));};
  xhr.onload=()=>{cleanup();resolve({ok:xhr.status>=200&&xhr.status<300,status:xhr.status,json:async()=>JSON.parse(xhr.responseText)})};
  xhr.onerror=()=>{cleanup();reject(new TypeError('Network connection failed.'))};xhr.ontimeout=()=>{cleanup();reject(new DOMException('Request timed out','TimeoutError'))};xhr.onabort=()=>{cleanup();reject(signal?.reason||new DOMException('Aborted','AbortError'))};
  signal?.addEventListener('abort',abort,{once:true});xhr.send(options.body);
})}
async function raw(path,method='GET',data,signal,progress,deltaHeader,fresh=false){
  const form=data instanceof FormData;
  const timeout=globalThis.AbortSignal?.timeout?.(progress?35000:20000);
  const effective=signal&&timeout&&globalThis.AbortSignal?.any?AbortSignal.any([signal,timeout]):signal||timeout;
  const options={method,signal:effective,credentials:'same-origin',...(method==='GET'?{cache:'no-store'}:{}),headers:{...(method==='GET'&&fresh?{'X-CRM-Refresh':'1'}:{}),...(deltaHeader?{'X-CRM-Delta':deltaHeader}:{}),Accept:'application/json','X-CSRF-TOKEN':csrf,...(currentUser!==null&&!['/api/me','/api/login','/api/login/verify'].includes(path)?{'X-CRM-User':String(currentUser)}:{}),...(form?{}:{'Content-Type':'application/json'})},body:data===undefined?undefined:form?data:JSON.stringify(data)};
  const r=progress&&form?await xhrRequest(path,options,progress):await fetch(path,options);
  let v;try{v=await r.json()}catch{v=null}
  if(r.ok && v===null)throw Object.assign(Error('Invalid server response. Refresh the application.'),{status:r.status});
  return {r,v:v||{}};
}
// Preserve the server's rate-limit retry window for background reads.
export function retryAfterMs(response,now=Date.now()){
  const value=response?.headers?.get?.('Retry-After');
  if(typeof value!=='string'||!value.trim())return 30000;
  const text=value.trim(),seconds=/^\d+(?:\.\d+)?$/.test(text)?Number(text):NaN;
  const delay=Number.isFinite(seconds)?seconds*1000:Date.parse(text)-now;
  return Number.isFinite(delay)?Math.max(1000,Math.min(delay,Number.MAX_SAFE_INTEGER-now)):30000;
}
async function refreshSession(){
  if(!recovery){const started=generation;recovery=raw('/api/me').then(({r,v})=>{if(!r.ok)throw Error('Unable to refresh the session.');if(started===generation&&v.csrf)csrf=v.csrf;return v}).finally(()=>{recovery=null})}
  return recovery;
}
export const refreshRead=(path,signal)=>api(path,'GET',undefined,signal,undefined,true);
export function api(path,method='GET',data,signal,progress,fresh=false){
  // Only identical, account-bound reads with no caller cancellation can share an in-flight response.
  // Writes/explicit refresh invalidate the sharing map; no completed result is cached here.
  if(method!=='GET'||fresh)sharedReads.clear();
  if(method!=='GET'||fresh||signal||progress||data!==undefined||currentUser===null||path==='/me')return requestApi(path,method,data,signal,progress,fresh);
  const key=JSON.stringify([generation,permissionScope,accountScope,path]);
  if(sharedReads.has(key))return sharedReads.get(key);
  const promise=requestApi(path,method,data,signal,progress,fresh).finally(()=>{if(sharedReads.get(key)===promise)sharedReads.delete(key)});
  if(sharedReads.size<64)sharedReads.set(key,promise);
  return promise;
}
async function requestApi(path,method='GET',data,signal,progress,fresh=false){
  const owner=currentUser,epoch=generation;const ticket=beginRead(path,method,owner);
  try {
  let {r,v}=await raw('/api'+path,method,data,signal,progress,ticket?.header,fresh);
  if(epoch!==generation||signal?.aborted)throw new DOMException('Request no longer current','AbortError');
  if(r.status===419){
    // CSRF middleware rejected this request before the controller; retry once only for the same session owner.
    const session=await refreshSession().catch(()=>null);
    if(epoch!==generation || (session?.user?.id??null)!==owner || !session){if(epoch===generation&&session&&(session.user?.id??null)!==owner)loggedOut('Your session changed. Sign in again.');throw Object.assign(Error('Session expired. Sign in again.'),{status:419})}
    ({r,v}=await raw('/api'+path,method,data,signal,progress,ticket?.header,fresh));
    if(epoch!==generation||signal?.aborted)throw new DOMException('Request no longer current','AbortError');
  }
  if(!r.ok){
    if(r.status===403||r.status===404)forgetRead(ticket);
    if(epoch===generation&&(r.status===401||v.code==='ACCOUNT_INACTIVE'||v.code==='SESSION_REVOKED'||v.code==='SESSION_CHANGED'||r.status===419)){
      loggedOut(v.message);refreshSession().catch(()=>{});
    }
    throw Object.assign(Error(Object.values(v.errors||{}).flat().join(' ')||v.message||(r.status===413?'Upload is too large for the server. Maximum file size is 2 MB.':`Request failed (${r.status})`)),{status:r.status,code:v.code,...(r.status===429?{retryAfterMs:retryAfterMs(r)}:{})});
  }
  if(ticket){
    if(epoch!==generation||signal?.aborted)throw new DOMException('Request no longer current','AbortError');
    if(r.headers?.get?.('X-CRM-Delta')==='1'){
      try{v=receiveRead(ticket,v)}catch(e){
        if(e.name==='AbortError')throw e;
        // A missing or invalid baseline is recoverable via one ordinary authorized GET.
        forgetRead(ticket);({r,v}=await raw('/api'+path,method,data,signal,progress,undefined,fresh));
        if(epoch!==generation||signal?.aborted)throw new DOMException('Request no longer current','AbortError');
        if(!r.ok){if(r.status===401||v.code==='SESSION_CHANGED'||v.code==='SESSION_REVOKED'||v.code==='ACCOUNT_INACTIVE')loggedOut(v.message);throw Object.assign(Error(v.message||'Sync recovery failed'),{status:r.status,code:v.code,...(r.status===429?{retryAfterMs:retryAfterMs(r)}:{})})}
      }
    }else forgetRead(ticket);
  }
  if(epoch===generation){
    if(path==='/me'||path==='/login/verify'||path.startsWith('/security/2fa/'))accept(v);
    else if(v.csrf)csrf=v.csrf;
    if((path==='/stats'||path==='/workspace/sync')&&String(v.permission_user_id)===String(currentUser))observePermissions(v.permissions);
    if(path==='/logout'){currentUser=null;generation++;resetReadScope();}
  }
  return v;
  }finally{finishRead(ticket)}
}
export async function authorizeChannel(socketId,channel){
  const {r,v}=await raw('/broadcasting/auth','POST',{socket_id:socketId,channel_name:channel});
  if(!r.ok)throw Error('Realtime authorization unavailable.');return v;
}
