// IDs remain strings to avoid losing precision on large databases.
export function cursorId(value){
  const id=String(value??'0');return /^\d{1,20}$/.test(id)?BigInt(id):0n;
}
export function newestCursor(a,b){return String(cursorId(a)>cursorId(b)?cursorId(a):cursorId(b));}
export function newMessageBatch(data,previous){
  if(previous===null)return null;
  const rows=(Array.isArray(data?.messages)?data.messages:[]).filter(x=>cursorId(x?.id)>cursorId(previous));
  if(!rows.length)return null;
  const unique=[...new Map(rows.map(x=>[String(x.id),x])).values()];
  // No body, filename or other message content is put on the lock screen.
  const many=unique.length>1||!!data.more;
  return {count:unique.length,more:!!data.more,sender:!many?String(unique[0].sender_name||'Team member').slice(0,150):'',
    label:many?`${unique.length}${data.more?'+':''} new messages`:`New message from ${String(unique[0].sender_name||'a team member').slice(0,150)}`};
}
export function readNotificationSettings(storage,owner){
  try{const value=JSON.parse(storage.getItem('crm-message-alert-settings:'+owner)||'{}');return {sound:value?.sound!==false,desktop:value?.desktop===true};}catch{return {sound:true,desktop:false}}
}
export function getSharedAlertCursor(storage,owner){
  try{const value=JSON.parse(storage.getItem('crm-message-alert-cursor:'+owner)||'null');return value&&typeof value.cursor==='string'?value:null;}catch{return null}
}
export function storeAlertCursor(storage,owner,cursor,unread,now=Date.now()){
  try{const previous=getSharedAlertCursor(storage,owner);storage.setItem('crm-message-alert-cursor:'+owner,JSON.stringify({cursor:newestCursor(previous?.cursor,cursor),unread,at:now}));}catch{}
}
export function canDesktopNotify(permission,enabled,hidden,focused){return enabled&&permission==='granted'&&(hidden||!focused);}
// A short two-tone chime, synthesized locally. No downloaded media or external requests.
export function playMessageChime(context){
  if(!context||context.state!=='running')return false;
  try{const now=context.currentTime;
    for(const [frequency,delay] of [[660,0],[880,.095]]){
      const osc=context.createOscillator(),gain=context.createGain();osc.type='sine';osc.frequency.value=frequency;
      const start=now+delay;gain.gain.setValueAtTime(.001,start);gain.gain.exponentialRampToValueAtTime(.11,start+.018);gain.gain.exponentialRampToValueAtTime(.001,start+.18);
      osc.connect(gain);gain.connect(context.destination);osc.onended=()=>{osc.disconnect();gain.disconnect()};osc.start(start);osc.stop(start+.19);
    }return true;
  }catch{return false;}
}
