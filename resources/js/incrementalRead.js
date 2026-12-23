// Private, tab-memory snapshots. No browser storage, no cross-account reuse.
const paths=new Set(['stats','contacts','people','permissions/people','logs','dashboard/analytics','dashboard/chat-users','dashboard/chat-conversations','calls/history','workforce/state','workforce/attendance','workforce/leave','workforce/live','workforce/notifications','workforce/balance']);
const MAX_ENTRIES=48, MAX_HEADER=6000, MAX_MEMORY=4_000_000;
const cache=new Map(), pending=new Map();
let sequence=0, session=0, bytes=0;
const own=(o,k)=>Object.prototype.hasOwnProperty.call(o,k);
const record=o=>o!==null&&typeof o==='object'&&!Array.isArray(o);
const safe=k=>typeof k==='string'&&!['__proto__','constructor','prototype'].includes(k);
const rowKey=row=>{const id=row?.id??row?.user_id??row?.peer_id??row?.peer?.id;return (typeof id==='string'||Number.isSafeInteger(id))&&/^[A-Za-z0-9_-]{1,64}$/.test(String(id))?'i'+id:null};
export function clearReadSnapshots(){cache.clear();pending.clear();bytes=0;session++;}
// Only the exact authorized query may be shown again, including an empty result.
export function peekReadSnapshot(path,owner){
  if(owner==null)return undefined;
  return cache.get(String(owner)+':'+path)?.value;
}
export function beginRead(path,method,owner){
  const route=path.split('?')[0].replace(/^\//,'');
  if(method!=='GET'||owner==null||(!paths.has(route)&&!/^chat\/[1-9][0-9]*\/history$/.test(route)))return null;
  const key=String(owner)+':'+path, old=cache.get(key), seq=++sequence;
  if(old){cache.delete(key);cache.set(key,old)}
  pending.set(key,seq);
  // Keep outstanding request tracking bounded even across many query strings.
  while(pending.size>128)pending.delete(pending.keys().next().value);
  return {key,seq,session,old,header:old?.header||'1'};
}
function drop(key){const entry=cache.get(key);if(entry){bytes-=entry.size;cache.delete(key)}}
export function forgetRead(ticket){if(ticket&&ticket.session===session&&pending.get(ticket.key)===ticket.seq){drop(ticket.key);pending.delete(ticket.key)}}
export function finishRead(ticket){if(ticket&&pending.get(ticket.key)===ticket.seq)pending.delete(ticket.key)}
function manifestHeader(manifest){
  if(manifest?.v!==1||!/^[a-f0-9]{24}$/.test(manifest?.root?.h||''))throw Error('Invalid sync manifest');
  const header=JSON.stringify(manifest).replace(/[^\x20-\x7e]/g,c=>'\\u'+c.charCodeAt(0).toString(16).padStart(4,'0'));
  if(header.length>MAX_HEADER)throw Error('Sync manifest exceeds header limit');return header;
}
export function mergeRead(value,patch){
  if(!record(patch))throw Error('Invalid sync patch');
  if(own(patch,'value'))return patch.value;
  if(own(patch,'object')){
    if(!record(value)||!record(patch.object)||!Array.isArray(patch.remove))throw Error('Invalid object patch');
    const next={...value};
    for(const k of patch.remove){if(!safe(k))throw Error('Invalid key');delete next[k]}
    for(const [k,p] of Object.entries(patch.object)){if(!safe(k)||(!own(next,k)&&!own(p,'value')))throw Error('Invalid object field');next[k]=mergeRead(own(next,k)?next[k]:undefined,p)}
    if(own(patch,'order')){if(!Array.isArray(patch.order)||new Set(patch.order).size!==patch.order.length||patch.order.length!==Object.keys(next).length||patch.order.some(k=>!safe(k)||!own(next,k)))throw Error('Invalid field order');return Object.fromEntries(patch.order.map(k=>[k,next[k]]))}
    return next;
  }
  if(own(patch,'rows')){
    if(!Array.isArray(value)||!Array.isArray(patch.rows)||!Array.isArray(patch.order))throw Error('Invalid list patch');
    const rows=new Map();for(const row of value){const k=rowKey(row);if(!k||rows.has(k))throw Error('Invalid cached row');rows.set(k,row)}
    for(const pair of patch.rows){if(!Array.isArray(pair)||pair.length!==2||rowKey(pair[1])!==pair[0])throw Error('Invalid updated row');rows.set(pair[0],pair[1])}
    if(new Set(patch.order).size!==patch.order.length||patch.order.some(k=>!rows.has(k)))throw Error('Invalid list order');
    return patch.order.map(k=>rows.get(k));
  }
  throw Error('Unknown sync patch');
}
export function receiveRead(ticket,envelope){
  if(!ticket||ticket.session!==session)throw new DOMException('Session changed','AbortError');
  if(envelope?.mode==='same'){
    if(!ticket.old)throw Error('Missing sync baseline');
    return ticket.old.value;
  }
  const header=manifestHeader(envelope?.manifest);
  let value;
  if(envelope.mode==='full'&&own(envelope,'data'))value=envelope.data;
  else if(envelope.mode==='delta'&&ticket.old)value=mergeRead(ticket.old.value,envelope.patch);
  else throw Error('Invalid sync response');
  // Reconstruct against the snapshot actually sent, not a newer concurrent response.
  if(pending.get(ticket.key)===ticket.seq){
    const size=JSON.stringify(value).length*2+header.length*2;
    drop(ticket.key);
    if(size<=MAX_MEMORY){cache.set(ticket.key,{header,value,size});bytes+=size;while(cache.size>MAX_ENTRIES||bytes>MAX_MEMORY)drop(cache.keys().next().value)}
  }
  return value;
}
