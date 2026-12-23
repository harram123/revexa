import {reportRefresh} from './RefreshNotice';
import {askConfirm} from './popupState';import {AlertPopup,SyncNotice} from './Popup';
import {peekRead} from './api';
import AppIcon from './Icon';import {getDraft,setDraft} from './chatDrafts';import {enqueue,queued,remove as removeQueued} from './outbox';
import Avatar from './Avatar';
import {outgoingMessages} from './outgoingMessages';
import {outgoingForView} from './sendQueue';
import CallHistory from './CallHistory';
import MessengerTabs from './MessengerTabs';
import MessageMenu from './MessageMenu';
import {CallIcon,useCalls} from './Calls';
import {allowed} from './workspacePermissions';
import {navigate} from './navigation';
import React, {useState,useEffect,useLayoutEffect,useRef,useCallback,useSyncExternalStore,useMemo,memo} from 'react';
import './chat.css';
import './calls.css';
import './outgoingMessages.css';

const LIMIT=2*1024*1024;
const EXTENSIONS='jpg,jpeg,png,webp,gif,pdf,doc,docx,xls,xlsx,ppt,pptx,txt,csv,mp3,wav,ogg,m4a,mp4,webm'.split(',');
const ACCEPT=EXTENSIONS.map(x=>'.'+x).join(',');
const REACTIONS=['👍','❤️','😂','😮','😢','🙏','🔥','🎉'];
const EMOJIS=['😀','😃','😄','😁','😆','😅','😂','🤣','🙂','😊','😍','🥰','😘','😎','🤔','🤩','😮','😢','😭','😤','😴','🤗','🙄','😇','👍','👎','👏','🙌','🙏','🤝','💪','✌️','❤️','💙','💚','💛','💜','🔥','🎉','🎊','✨','⭐','✅','❌','💯','💬','📌','📎','📷','📄','💻','📅','⏰','🚀','🎯','🌟','☕','🎁','🌈','🏆'];
const EMPTY={messages:[],has_older:false,has_newer:false,latest_id:0,typing:false};
const isImage=m=>['image/jpeg','image/png','image/webp','image/gif'].includes(m.attachment_mime);
const online=u=>!!u?.last_seen_at && Date.now()-Date.parse(u.last_seen_at)<90000;
const clock=s=>s?new Date(s).toLocaleTimeString([],{hour:'numeric',minute:'2-digit'}):'';
const date=s=>s?new Date(s).toLocaleDateString([],{day:'numeric',month:'short',year:'numeric'}):'';
const short=(s,n=110)=>s?.length>n?s.slice(0,n)+'…':s;
const size=n=>n==null?'File':n<1024?`${n} B`:n<1024*1024?`${Math.ceil(n/1024)} KB`:`${(n/(1024*1024)).toFixed(2)} MB`;
const id=()=>globalThis.crypto.randomUUID?.() || '10000000-1000-4000-8000-100000000000'.replace(/[018]/g,c=>(Number(c)^globalThis.crypto.getRandomValues(new Uint8Array(1))[0]&15>>Number(c)/4).toString(16));
const ignored=e=>e?.name==='AbortError';
const deadline=()=>globalThis.AbortSignal?.timeout?.(20000);
function Icon({name,size=19}){
  const paths={search:<><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></>,clip:<path d="M20 11.5 11 20a5 5 0 0 1-7-7L14 3a3.5 3.5 0 0 1 5 5L9 18a2 2 0 0 1-3-3l9-9"/>,smile:<><circle cx="12" cy="12" r="9"/><path d="M8 14c2 3 6 3 8 0M9 9h.01M15 9h.01"/></>,send:<><path d="m22 2-7 20-4-9L2 9zM22 2 11 13"/></>,back:<path d="m15 18-6-6 6-6"/>,next:<path d="m9 18 6-6-6-6"/>,close:<path d="m6 6 12 12M18 6 6 18"/>,more:<><circle cx="5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/></>,file:<><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6M8 13h8M8 17h5"/></>,download:<><path d="M12 3v12m-5-5 5 5 5-5M4 17v4h16v-4"/></>,chat:<path d="M21 11a8 8 0 0 1-8 8H7l-4 3v-7a8 8 0 0 1 8-12h2a8 8 0 0 1 8 8Z"/>,refresh:<><path d="M20 7v5h-5M4 17v-5h5"/><path d="M5 8a8 8 0 0 1 13-2l2 6M4 12l2 6a8 8 0 0 0 13-2"/></>,down:<path d="m6 9 6 6 6-6"/>,reply:<path d="m10 8-6 5 6 5v-4h4c4 0 5 2 6 4 0-7-3-9-10-9z"/>,edit:<><path d="m16 4 4 4M4 20l4-1L21 6l-4-4L4 15z"/></>,check:<path d="m5 12 4 4 10-10"/>};
  return <svg width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">{paths[name]}</svg>;
}
function Face({person}){return <Avatar u={person} className="cvchat-avatar" style={{'--avatar-hue':(Number(person.id||1)*47)%360}}>{online(person)&&<i/>}</Avatar>}
function Tool({icon,label,children,buttonRef,className='',...props}){return <button ref={buttonRef} type="button" title={label} aria-label={label} className={"cvchat-tool "+className} {...props}>{children||<Icon name={icon}/>}</button>}

export default function Chat({tab='chats',unreadOnly=false,...props}){
  return tab==='calls'?<CallHistory user={props.user}/>:<ChatsPane key={unreadOnly?'unread':'all'} unreadOnly={unreadOnly} {...props}/>;
}

const contactPath=(term,cursor,unreadOnly=false)=>`/contacts?cursor_mode=1&q=${encodeURIComponent(term)}${unreadOnly?'&unread_only=1':''}${cursor?'&cursor='+encodeURIComponent(cursor):''}`;
function ChatsPane({user,notify,api,connected=false,wordSearch=false,unreadOnly=false}){
  const [contacts,setContacts]=useState(()=>{const cached=peekRead(contactPath('',null,unreadOnly));return cached?{...cached,current_page:1}:{data:[],current_page:1,next_cursor:null,prev_cursor:null}}),[q,setQ]=useState(''),[peer,setPeer]=useState(null),[revision,setRevision]=useState(0),[error,setError]=useState(''),[loading,setLoading]=useState(()=>peekRead(contactPath('',null,unreadOnly))===undefined),[sending,setSending]=useState(false),[contactRefreshing,setContactRefreshing]=useState(false);
  const page=useRef(1),query=useRef(''),activeCursor=useRef(null),loadedPath=useRef(peekRead(contactPath('',null,unreadOnly))!==undefined?contactPath('',null,unreadOnly):null),request=useRef(null),mounted=useRef(true),lastRefresh=useRef(0),refreshTimer=useRef(null);
  const load=useCallback(async(p=page.current,term=query.current,manual=false,cursor=null,explicit=false)=>{
    if(!manual&&request.current)return;
    if(manual)request.current?.abort();
    const controller=new AbortController();request.current=controller;setContactRefreshing(explicit);
    const timeout=setTimeout(()=>controller.abort(),20000);
    const path=contactPath(term,cursor,unreadOnly);if(manual){if(loadedPath.current!==path){const cached=peekRead(path);setContacts(cached?{...cached,current_page:p}:{data:[],current_page:p,next_cursor:null,prev_cursor:null});setLoading(cached===undefined);loadedPath.current=cached!==undefined?path:null;}else setLoading(false);setError('')}
    try{
      const value=await api(path,'GET',undefined,controller.signal,undefined,explicit);
      if(!mounted.current||request.current!==controller)return;
      setContacts(old=>old.current_page===p&&Object.keys(value).every(k=>old[k]===value[k])&&Object.keys(old).every(k=>k==='current_page'||Object.prototype.hasOwnProperty.call(value,k))?old:{...value,current_page:p});loadedPath.current=path;activeCursor.current=cursor;page.current=p;query.current=term;lastRefresh.current=Date.now();setError('');if(explicit)reportRefresh('Contacts');
    }catch(e){if(mounted.current&&request.current===controller){if(e.status===403||e.status===404){loadedPath.current=null;setContacts({data:[],current_page:1,next_cursor:null,prev_cursor:null});setPeer(null);}if(!ignored(e)||manual)setError(ignored(e)?'Contacts request timed out. Try refresh.':e.message);if(explicit)reportRefresh('Contacts',ignored(e)?'Contacts request timed out. Try again.':e)}}
    finally{clearTimeout(timeout);if(request.current===controller){request.current=null;if(mounted.current){setLoading(false);setContactRefreshing(false)}}}
  },[api,unreadOnly]);
  const refreshContacts=useCallback(()=>{
    if(document.hidden||page.current!==1)return;
    clearTimeout(refreshTimer.current);
    refreshTimer.current=setTimeout(()=>{if(mounted.current&&!document.hidden&&page.current===1)load(1,query.current)},Math.max(300,1800-(Date.now()-lastRefresh.current)));
  },[load]);
  useEffect(()=>{mounted.current=true;return()=>{mounted.current=false;request.current?.abort();clearTimeout(refreshTimer.current)}},[]);
  useEffect(()=>{const t=setTimeout(()=>{query.current=q;page.current=1;load(1,q,true)},250);return()=>clearTimeout(t)},[q,load]);
  useEffect(()=>{
    const changed=e=>{if(document.hidden)return;setRevision(x=>x+1);if(e.detail?.kind!=='typing')refreshContacts()};
    window.addEventListener('crm:chat-changed',changed);
    const t=setInterval(()=>{if(!document.hidden&&navigator.onLine&&page.current===1)load()},connected?60000:25000);
    return()=>{clearInterval(t);window.removeEventListener('crm:chat-changed',changed)};
  },[connected,load,refreshContacts]);
  const current=contacts.data.find(x=>Number(x.id)===Number(peer?.id))||peer;
  return <div className={'cvchat '+(peer?'cvchat-selected':'')}>
    <section className="cvchat-contacts" aria-label="Conversations">
      <div className="cvchat-listhead"><div className="cvchat-kicker">TEAM MESSENGER</div><MessengerTabs active="chats" busy={sending} user={user}/><div className="cvchat-titleline"><h2>{unreadOnly?'Unread chats':'Chats'}</h2><Tool icon="refresh" label="Refresh contacts" disabled={contactRefreshing} aria-busy={contactRefreshing} onClick={()=>load(query.current===q?page.current:1,q,true,query.current===q?activeCursor.current:null,true)}/></div><span className="cvchat-connection"><i className={connected?'is-live':''}/>{connected?'Live connection':'Automatic sync'}</span>{unreadOnly&&<button type="button" className="secondary" disabled={sending} onClick={()=>navigate('/messenger')}>Show all chats</button>}<div className="cvchat-searchfield"><Icon name="search"/><input aria-label="Search contacts" placeholder="Search people…" value={q} maxLength={100} onChange={e=>setQ(e.target.value)}/>{q&&<Tool icon="close" label="Clear contact search" onClick={()=>setQ('')}/>}</div></div>
      <div className="cvchat-contactscroll">{loading&&<div className="cvchat-listnotice">Loading conversations…</div>}<SyncNotice message={error} title="Chat contacts"/>{!loading&&!error&&!contacts.data.length&&<div className="cvchat-listnotice">{unreadOnly?'No unread conversations.':'No matching contacts.'}</div>}{contacts.data.map(u=><button key={u.id} type="button" disabled={sending} className={'cvchat-contact '+(Number(peer?.id)===Number(u.id)?'is-active':'')} onClick={()=>setPeer(u)}><Face person={u}/><span className="cvchat-contactcopy"><span className="cvchat-contacttop"><strong>{u.name}</strong><small>{u.last_message_at?clock(u.last_message_at):''}</small></span><span className="cvchat-contactbottom"><span>{u.preview||`${u.role} · ${online(u)?'Online':'Offline'}`}</span>{Number(u.unread)>0&&<b className="cvchat-unread">{u.unread>=100?'99+':u.unread}</b>}</span></span></button>)}</div>
      <div className="cvchat-contactpager"><Tool icon="back" label="Previous contacts" disabled={loading||!contacts.prev_cursor} onClick={()=>load(Math.max(1,contacts.current_page-1),q,true,contacts.prev_cursor)}/><small>Page {contacts.current_page}</small><Tool icon="next" label="Next contacts" disabled={loading||!contacts.next_cursor} onClick={()=>load(contacts.current_page+1,q,true,contacts.next_cursor)}/></div>
    </section>
    {peer?<Thread key={peer.id} user={user} peer={current} api={api} revision={revision} connected={connected} wordSearch={wordSearch} onClose={()=>{setPeer(null);setSending(false)}} notify={notify} refreshContacts={refreshContacts} onSending={setSending}/>:<section className="cvchat-empty"><div className="cvchat-emptyicon"><Icon name="chat" size={38}/></div><span className="cvchat-kicker">PRIVATE TEAM COMMUNICATION</span><h2>Good conversations start here.</h2><p>Choose a teammate to send messages, share files and stay connected.</p><div className="cvchat-security">Session-protected · Private attachments · 2 MB per file</div></section>}
  </div>;
}

function LazyPreview({message}){
  const box=useRef(null),[visible,setVisible]=useState(false),[failed,setFailed]=useState(false);
  useEffect(()=>{if(!globalThis.IntersectionObserver){setVisible(true);return}const observer=new IntersectionObserver(entries=>setVisible(entries[0].isIntersecting),{rootMargin:'220px'});if(box.current)observer.observe(box.current);return()=>observer.disconnect()},[]);
  return <a className="cvchat-image" ref={box} href={`/api/attachments/${message.id}`} title="Download image">{visible&&!failed?<img loading="lazy" decoding="async" src={`/api/attachments/${message.id}?preview=1&thumbnail=1`} alt={message.attachment_name} onError={()=>setFailed(true)}/>:<span className="cvchat-image-placeholder"><Icon name="file" size={25}/>{failed?'Preview unavailable':'Image attachment'}</span>}</a>;
}

const MessageBubble=memo(function MessageBubble({m,mine,userId,peerName,menu,onMenu,onReply,onReact,onEdit,onDelete,onCopy,readOnly,onJump,user}){
  const menuAnchor=useRef(null);
  const ownReaction=m.reactions?.find(r=>r.user_id===userId)?.emoji;
  const deleted=!!m.deleted_at;
  return <div className={'cvchat-message '+(mine?'is-mine':'is-theirs')}>
    <div className={'cvchat-bubble '+(deleted?'is-deleted':'')}>
      {deleted?<div className="cvchat-deleted">Message deleted</div>:<>
        {m.reply&&<div className="cvchat-quote"><b>{m.reply.sender_id===userId?'You':peerName}</b><span>{m.reply.text}</span></div>}
        {m.attachment_name&&(allowed(user,'chat.download')?<div className="cvchat-filecard">{isImage(m)&&<LazyPreview message={m}/>}<a className="cvchat-filelink" href={`/api/attachments/${m.id}`}><span className="cvchat-fileicon"><Icon name="file" size={23}/></span><span><b>{m.attachment_name}</b><small>{size(m.attachment_size)} · Download</small></span><Icon name="download" size={17}/></a></div>:<div className="perm-disabled-file">{m.attachment_name} · File access restricted</div>)}
        {m.body&&<div className="cvchat-body">{m.body}</div>}
      </>}
      <div className="cvchat-meta">{readOnly&&<span>{date(m.created_at)}</span>}{m.edited_at&&<span>Edited</span>}<span>{clock(m.created_at)}</span>{mine&&<span className={'cvchat-ticks '+(m.read_at?'is-read':'')} title={m.read_at?'Seen':m.delivered_at?'Delivered':'Sent'} aria-label={m.read_at?'Seen':m.delivered_at?'Delivered':'Sent'}>{m.read_at||m.delivered_at?'✓✓':'✓'}</span>}</div>
      {!deleted&&m.reactions?.length>0&&<div className="cvchat-reactions">{[...new Set(m.reactions.map(x=>x.emoji))].map(emoji=><button className={ownReaction===emoji?'my-reaction':''} key={emoji} type="button" disabled={readOnly||!allowed(user,'chat.react')} title={ownReaction===emoji?'Remove your reaction':'React '+emoji} onClick={()=>onReact(m,ownReaction===emoji?null:emoji)}>{emoji} {m.reactions.filter(x=>x.emoji===emoji).length}</button>)}</div>}
      {!readOnly&&!deleted&&<div className="cvchat-msgtools"><Tool icon="more" label="Message actions" buttonRef={menuAnchor} onClick={()=>onMenu(menu===m.id?null:m.id)} aria-expanded={menu===m.id}/>{menu===m.id&&<MessageMenu anchor={menuAnchor} mine={mine} onClose={()=>onMenu(null)}>{allowed(user,'chat.react')&&<div className="cvchat-quickreactions">{REACTIONS.map(emoji=><button type="button" key={emoji} title={'React '+emoji} className={ownReaction===emoji?'selected':''} onClick={()=>onReact(m,ownReaction===emoji?null:emoji)}>{emoji}</button>)}</div>}{allowed(user,'chat.send')&&<button type="button" onClick={()=>onReply(m)}><Icon name="reply"/> Reply</button>}{m.body&&<button type="button" onClick={()=>onCopy(m.body)}><AppIcon name="copy"/> Copy text</button>}{allowed(user,'chat.edit')&&mine&&m.body&&<button type="button" onClick={()=>onEdit(m)}><Icon name="edit"/> Edit message</button>}{allowed(user,'chat.delete')&&mine&&<button type="button" className="cvchat-danger" onClick={()=>onDelete(m)}><AppIcon name="ban"/> Delete for everyone</button>}</MessageMenu>}</div>}
      {readOnly&&onJump&&<button type="button" className="cvchat-jump" onClick={()=>onJump(m.id)}>View in conversation</button>}
    </div>
  </div>
});

function OutgoingBubble({row,user,peerName}){
  if(row.status==='sent')return <MessageBubble m={row.message} mine userId={user.id} peerName={peerName} user={user} readOnly/>;
  const failed=row.status==='failed',uploading=row.status==='sending'&&row.file;
  const label=failed?'Not sent — retry':row.status==='offline'?'Waiting for connection':row.status==='retrying'?'Retrying…':uploading?`Uploading ${row.progress??0}%`:row.status==='sending'?'Sending…':'Queued';
  return <div className="cvchat-message is-mine cvchat-outgoing" data-outgoing-status={row.status}>
    <div className={'cvchat-bubble '+(failed?'cvchat-send-failed':'')}>
      {row.reply&&<div className="cvchat-quote"><b>{row.reply.sender_id===user.id?'You':peerName}</b><span>{row.reply.text}</span></div>}
      {row.file&&<div className="cvchat-filecard"><div className="cvchat-filelink"><span className="cvchat-fileicon"><Icon name="file" size={23}/></span><span><b>{row.file.name}</b><small>{size(row.file.size)} · Pending upload</small></span></div></div>}
      {row.body&&<div className="cvchat-body">{row.body}</div>}
      {uploading&&<progress className="cvchat-pending-progress" value={row.progress??0} max={100} aria-label="Attachment upload progress"/>}
      <div className="cvchat-meta"><span>{clock(new Date(row.created).toISOString())}</span><span className={'cvchat-pending-label '+(failed?'is-failed':'')} role="status" title={label}><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">{failed?<><circle cx="12" cy="12" r="9"/><path d="M12 7v6m0 4h.01"/></>:<><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></>}</svg>{label}</span></div>
      {failed&&<div className="cvchat-pending-error">{row.error}</div>}
      {failed&&<div className="cvchat-pending-actions"><button type="button" onClick={()=>outgoingMessages.retry(user.id,row.clientId)}><Icon name="refresh" size={14}/> Retry</button><button type="button" onClick={async()=>{if(await askConfirm('Remove this local pending message? If the server already received it, its saved copy will remain in chat.',{confirmLabel:'Remove pending message'}))outgoingMessages.discard(user.id,row.clientId)}}>Remove</button></div>}
    </div>
  </div>;
}

function Thread({user,peer,api,connected,wordSearch,revision,onClose,notify,refreshContacts,onSending}){
  const base='/chat/'+peer.id;
  const calls=useCalls();
  const [view,setView]=useState(EMPTY),[loading,setLoading]=useState(true),[error,setError]=useState(''),[text,setText]=useState(()=>getDraft(user.id,peer.id)),[file,setFile]=useState(null),[preview,setPreview]=useState(null),[reply,setReply]=useState(null),[editing,setEditing]=useState(null),[busy,setBusy]=useState(false),[emojiOpen,setEmojiOpen]=useState(false),[menu,setMenu]=useState(null),[searchOpen,setSearchOpen]=useState(false),[searchText,setSearchText]=useState(''),[searchResult,setSearchResult]=useState(null),[searchBusy,setSearchBusy]=useState(false),[searchError,setSearchError]=useState(''),[typing,setTyping]=useState(false),[drag,setDrag]=useState(false),[searchMode,setSearchMode]=useState(wordSearch?'words':'literal'),[galleryOpen,setGalleryOpen]=useState(false);
  const [queuedRows,setQueuedRows]=useState([]);
  const outgoing=useSyncExternalStore(outgoingMessages.subscribe,outgoingMessages.snapshot);
  const visibleOutgoing=useMemo(()=>outgoingForView(outgoing,user.id,peer.id,view),[outgoing,user.id,peer.id,view]);
  useEffect(()=>{let active=true;const refresh=()=>queued(user.id).then(rows=>{if(active)setQueuedRows(rows.filter(x=>String(x.peer)===String(peer.id)))}).catch(()=>{});refresh();window.addEventListener('crm:outbox-changed',refresh);return()=>{active=false;window.removeEventListener('crm:outbox-changed',refresh)}},[user.id,peer.id]);
  const state=useRef(EMPTY),alive=useRef(true),pageRequest=useRef(null),syncRequest=useRef(null),searchRequest=useRef(null),pageBusy=useRef(false),actionBusy=useRef(false),sendBusy=useRef(false),searching=useRef(false),searchTerm=useRef(''),livePage=useRef(true),atBottom=useRef(true),scrollIntent=useRef('bottom'),list=useRef(null),input=useRef(null),fileInput=useRef(null),pending=useRef(null),lastSync=useRef(0),idleTicks=useRef(0),retryAt=useRef(0),failures=useRef(0),syncTimer=useRef(null),typingTimer=useRef(null),lastTyping=useRef(0),typingSent=useRef(false),readRequest=useRef(false),readThrough=useRef(0),readMore=useRef(false);
  const commit=useCallback(value=>{state.current=value;if(alive.current){outgoingMessages.observe(user.id,peer.id,value.messages);setView(value)}},[user.id,peer.id]);
  const showTyping=useCallback(value=>{clearTimeout(typingTimer.current);setTyping(!!value);if(value)typingTimer.current=setTimeout(()=>{if(alive.current)setTyping(false)},6500)},[]);
  const markRead=useCallback(async()=>{
    const rows=state.current.messages;const through=rows.at(-1)?.id||0;
    if(!alive.current||document.hidden||searching.current||!livePage.current||!atBottom.current||!through||readRequest.current)return;
    if(!readMore.current&&(through<=readThrough.current||!rows.some(m=>m.sender_id!==user.id&&!m.read_at)))return;
    readRequest.current=true;
    try{const data=await api(base+'/read','POST',{through},deadline());if(alive.current){readThrough.current=through;readMore.current=!!data.more;refreshContacts()}}catch{}finally{readRequest.current=false}
  },[api,base,user.id,refreshContacts]);
  const load=useCallback(async(direction='latest',cursor=null,manual=false)=>{
    pageRequest.current?.abort();syncRequest.current?.abort();
    const controller=new AbortController();pageRequest.current=controller;pageBusy.current=true;setLoading(true);setError('');setMenu(null);
    const timer=setTimeout(()=>controller.abort(),20000);
    try{
      const data=await api(base+'/history'+(direction==='latest'?'':`?${direction}=${cursor}`),'GET',undefined,controller.signal,undefined,manual);
      if(!alive.current||pageRequest.current!==controller)return false;
      if(!data.messages.length&&direction!=='latest'){pageRequest.current=null;return load('latest')}
      livePage.current=!data.has_newer;scrollIntent.current=direction==='after'&&data.has_newer?'top':'bottom';atBottom.current=scrollIntent.current==='bottom';
      commit(data);showTyping(data.typing);if(manual)reportRefresh('Messages');return true;
    }catch(e){if(alive.current&&pageRequest.current===controller){if(e.status===403){commit(EMPTY);setError('This conversation is no longer available.')}else setError(ignored(e)?'Conversation request timed out. Try again.':e.message);if(manual)reportRefresh('Messages',ignored(e)?'Conversation request timed out. Try again.':e)}return false}
    finally{clearTimeout(timer);if(pageRequest.current===controller){pageRequest.current=null;pageBusy.current=false;if(alive.current)setLoading(false)}}
  },[api,base,commit,showTyping]);
  const sync=useCallback(async()=>{
    if(!alive.current||document.hidden||!navigator.onLine||pageBusy.current||actionBusy.current||searching.current||syncRequest.current||Date.now()<retryAt.current)return;
    if(Date.now()-lastSync.current<900)return;
    lastSync.current=Date.now();const controller=new AbortController();syncRequest.current=controller;
    const timer=setTimeout(()=>controller.abort(),18000);
    const current=state.current;const live=livePage.current&&atBottom.current;
    try{
      const data=await api(base+'/sync','POST',{live,known:current.messages.map(m=>({id:m.id,version:m.version}))},controller.signal);
      if(!alive.current||controller.signal.aborted||syncRequest.current!==controller||pageBusy.current||actionBusy.current||searching.current)return;
      const rows=new Map(current.messages.map(m=>[m.id,m]));data.messages.forEach(m=>rows.set(m.id,m));
      const next=data.ids.map(id=>rows.get(id)).filter(Boolean);
      const changed=data.messages.length>0||next.length!==current.messages.length||next.some((m,i)=>m.id!==current.messages[i]?.id);
      if(live&&changed&&atBottom.current)scrollIntent.current='bottom';
      commit({...current,...data,messages:next,has_newer:live?data.has_newer:data.latest_id>(next.at(-1)?.id||0)});
      showTyping(data.typing);setError('');failures.current=0;retryAt.current=0;idleTicks.current=changed||data.typing?0:Math.min(8,idleTicks.current+1);
    }catch(e){if(alive.current&&!ignored(e)){failures.current++;retryAt.current=Date.now()+Math.max(e.status===429?(e.retryAfterMs??30000):0,Math.min(60000,4000*2**Math.min(failures.current,4)));if(e.status===403)commit(EMPTY);setError(e.status===403?'This conversation is no longer available.':e.message)}}
    finally{clearTimeout(timer);if(syncRequest.current===controller)syncRequest.current=null;if(alive.current)markRead()}
  },[api,base,commit,showTyping,markRead]);
  useEffect(()=>{alive.current=true;load();return()=>{alive.current=false;pageRequest.current?.abort();syncRequest.current?.abort();searchRequest.current?.abort();clearTimeout(syncTimer.current);clearTimeout(typingTimer.current)}},[load]);
  useEffect(()=>{let stopped=false,t;const tick=async()=>{await sync();if(!stopped)t=setTimeout(tick,connected?30000:idleTicks.current>=4?15000:5000)};t=setTimeout(tick,connected?30000:5000);return()=>{stopped=true;clearTimeout(t)}},[sync,connected]);
  useEffect(()=>{idleTicks.current=0;clearTimeout(syncTimer.current);syncTimer.current=setTimeout(sync,Math.max(200,1000-(Date.now()-lastSync.current)));return()=>clearTimeout(syncTimer.current)},[revision,sync]);
  useEffect(()=>{const f=()=>{if(!document.hidden){idleTicks.current=0;sync();markRead()}};document.addEventListener('visibilitychange',f);window.addEventListener('online',f);return()=>{document.removeEventListener('visibilitychange',f);window.removeEventListener('online',f)}},[sync,markRead]);
  useLayoutEffect(()=>{const el=list.current;if(!el||searchOpen)return;if(scrollIntent.current==='bottom'){el.scrollTop=el.scrollHeight;atBottom.current=true}else if(scrollIntent.current==='top'){el.scrollTop=0;atBottom.current=el.scrollHeight<=el.clientHeight+100}scrollIntent.current=null;markRead()},[view,searchOpen,markRead]);
  // The optimistic tail is not part of the server's bounded history window.
  useLayoutEffect(()=>{if(list.current&&!searchOpen&&livePage.current&&atBottom.current)list.current.scrollTop=list.current.scrollHeight},[visibleOutgoing,searchOpen]);
  useEffect(()=>{if(!file||!['image/png','image/jpeg','image/webp','image/gif'].includes(file.type)){setPreview(null);return}const url=URL.createObjectURL(file);setPreview(url);return()=>URL.revokeObjectURL(url)},[file]);
  useEffect(()=>{const escape=e=>{if(e.key==='Escape'){setMenu(null);setEmojiOpen(false)}};window.addEventListener('keydown',escape);return()=>window.removeEventListener('keydown',escape)},[]);
  const type=useCallback(value=>{if(!allowed(user,'chat.send'))return;if(!value.trim()){if(typingSent.current){typingSent.current=false;api(base+'/typing','POST',{typing:false},deadline()).catch(()=>{})}return}if(Date.now()-lastTyping.current>=3000){lastTyping.current=Date.now();typingSent.current=true;api(base+'/typing','POST',{typing:true},deadline()).catch(()=>{})}},[api,base,user]);
  function changeText(value){setText(value);if(!editing)setDraft(user.id,peer.id,value);pending.current=null;type(value)}
  function attach(next){if(!allowed(user,'chat.upload')||!next||busy||editing)return;if(next.size>LIMIT){notify('File exceeds the 2 MB limit.');return}if(next.size===0){notify('Empty files cannot be attached.');return}if(!EXTENSIONS.includes(next.name.split('.').at(-1).toLowerCase())){notify('Unsupported file type. Use an image, PDF, Office document, text, audio or video.');return}setFile(next);pending.current=null;setEmojiOpen(false)}
  function insertEmoji(emoji){const el=input.current;const a=el?.selectionStart??text.length,b=el?.selectionEnd??text.length;const value=text.slice(0,a)+emoji+text.slice(b);if(value.length>10000)return;changeText(value);requestAnimationFrame(()=>{el?.focus();el?.setSelectionRange(a+emoji.length,a+emoji.length)})}
  async function send(e){
    e.preventDefault();if(blocked||!allowed(user,editing?'chat.edit':'chat.send')||(file&&!allowed(user,'chat.upload')))return;if(sendBusy.current||actionBusy.current||(!text.trim()&&!file)||editing&&!text.trim())return;
    if(!editing){
      // Snapshot the draft before accepting it. A later response must never touch the next draft.
      const body=text.trim(),attachment=file,quote=reply?{id:reply.id,sender_id:reply.sender_id,text:short(reply.body||reply.attachment_name||'Message',140)}:null;
      if(!navigator.onLine){
        if(attachment){notify('Files require an online connection. Your draft is retained.');return;}
        // Keep the existing opt-in durable offline queue for explicitly offline text.
        if(!(await askConfirm('Save this text on this device for automatic sending when you reconnect? Queued text is removed on sign-out and expires after 24 hours.',{confirmLabel:'Queue message'}))||!alive.current)return;
        sendBusy.current=true;
        try{
          pending.current=pending.current||id();await enqueue(user.id,peer.id,body,pending.current,quote?.id);
          if(alive.current){setText(current=>{if(current===text){setDraft(user.id,peer.id,'');return ''}return current});setReply(current=>current===reply?null:current);pending.current=null;input.current?.focus();}
          window.dispatchEvent(new Event('crm:outbox-changed'));
        }catch(e){if(alive.current)notify(e.message)}finally{sendBusy.current=false}return;
      }
      try{
        // Queue admission is synchronous. No await, global busy state, or history reload on each send.
        outgoingMessages.add({owner:user.id,peer:peer.id,clientId:id(),body,file:attachment,reply:quote});
      }catch(e){notify(e.message);return}
      setError('');setText('');setDraft(user.id,peer.id,'');setFile(null);setReply(null);setEmojiOpen(false);pending.current=null;type('');
      atBottom.current=true;scrollIntent.current='bottom';
      if(!livePage.current||state.current.has_newer)load();
      input.current?.focus();return;
    }
    // Editing an existing server message retains the original local edit lock only.
    sendBusy.current=true;actionBusy.current=true;syncRequest.current?.abort();setBusy(true);onSending(true);setError('');setEmojiOpen(false);
    try{
      const message=await api(`${base}/messages/${editing.id}`,'PATCH',{body:text.trim()},deadline());
      if(alive.current){commit({...state.current,messages:state.current.messages.map(m=>m.id===message.id?message:m)});setText(getDraft(user.id,peer.id));setFile(null);setReply(null);setEditing(null);pending.current=null;type('');refreshContacts()}
    }catch(e){if(alive.current)setError(e.name==='TimeoutError'||ignored(e)?'Edit request timed out. Please retry.':e.message)}
    finally{sendBusy.current=false;actionBusy.current=false;if(alive.current){setBusy(false);onSending(false);input.current?.focus();sync()}}
  }
  async function mutate(m,method,suffix='',data){if(actionBusy.current)return;actionBusy.current=true;syncRequest.current?.abort();setMenu(null);try{const changed=await api(`${base}/messages/${m.id}${suffix}`,method,data,deadline());if(alive.current){commit({...state.current,messages:state.current.messages.map(x=>x.id===changed.id?changed:x)});refreshContacts()}}catch(e){if(alive.current)notify(e.message)}finally{actionBusy.current=false;if(alive.current)sync()}}
  function chooseReply(m){if(busy)return;setMenu(null);if(editing){setEditing(null);setText(getDraft(user.id,peer.id))}setReply(m);pending.current=null;input.current?.focus()}
  function chooseEdit(m){if(busy)return;setMenu(null);setEditing(m);setText(m.body||'');setReply(null);setFile(null);pending.current=null;input.current?.focus()}
  async function copy(value){setMenu(null);try{if(navigator.clipboard&&window.isSecureContext)await navigator.clipboard.writeText(value);else{const area=document.createElement('textarea');area.value=value;area.style.position='fixed';area.style.opacity='0';document.body.appendChild(area);area.select();const ok=document.execCommand('copy');area.remove();if(!ok)throw Error('Copy failed')}notify('Message copied')}catch{notify('Unable to copy automatically. Select the text and copy it manually.')}}
  function closeSearch(){searchRequest.current?.abort();searching.current=false;setSearchOpen(false);setGalleryOpen(false);setSearchBusy(false);setSearchResult(null);setSearchError('');setSearchText('');scrollIntent.current='bottom';sync()}
  async function search(e,cursor=null,gallery=galleryOpen){e?.preventDefault();const term=gallery?'Shared files':cursor?searchTerm.current:searchText.trim();if(!term||term.length>120)return;searchRequest.current?.abort();const controller=new AbortController();searchRequest.current=controller;setSearchBusy(true);setSearchError('');searchTerm.current=term;const timer=setTimeout(()=>controller.abort(),20000);try{const data=await api(gallery?`${base}/media${cursor?'?before='+cursor:''}`:`${base}/search?q=${encodeURIComponent(term)}&mode=${searchMode}${cursor?'&before='+cursor:''}`,'GET',undefined,controller.signal);if(alive.current&&searching.current&&searchRequest.current===controller){setSearchResult(data);if(list.current)list.current.scrollTop=0}}catch(e){if(alive.current&&searching.current&&searchRequest.current===controller){if(e.status===403){setSearchResult(null);commit(EMPTY)}setSearchError(ignored(e)?'Search timed out. Try again.':e.message)}}finally{clearTimeout(timer);if(searchRequest.current===controller){searchRequest.current=null;if(alive.current)setSearchBusy(false)}}}
  const last=view.messages.at(-1)?.id||0;
  const person=view.peer||peer;const archived=person.status&&person.status!=='active';const blocked=archived||person.can_send===false;
  return <section className="cvchat-thread" aria-label={'Chat with '+peer.name}>
    <div className="cvchat-threadhead"><span className="cvchat-mobileback"><Tool icon="back" label="Back to contacts" disabled={busy} onClick={onClose}/></span><Face person={person}/><div className="cvchat-threadperson"><strong>{person.name}</strong><small>{archived?'Inactive account · read-only history':typing?`${person.name} is typing…`:online(person)?'Online now':person.last_seen_at?'Last seen '+new Date(person.last_seen_at).toLocaleString([],{dateStyle:'short',timeStyle:'short'}):person.role}</small></div><div className="cvchat-headeractions">{allowed(user,'calls.voice')&&<Tool className="cvchat-call-tool" label="Voice call" disabled={blocked||busy||!!calls?.active} onClick={()=>calls?.start(person,'voice')}><CallIcon name="phone"/></Tool>}{allowed(user,'calls.video')&&<Tool className="cvchat-call-tool" label="Video call" disabled={blocked||busy||!!calls?.active} onClick={()=>calls?.start(person,'video')}><CallIcon name="video"/></Tool>}{allowed(user,'chat.download')&&<Tool icon="file" label={galleryOpen?'Close shared files':'Shared files and images'} disabled={busy} onClick={()=>{if(galleryOpen)closeSearch();else{searching.current=true;syncRequest.current?.abort();setGalleryOpen(true);setSearchOpen(true);setSearchResult(null);setMenu(null);search(null,null,true)}}}/>}{allowed(user,'chat.search')&&<Tool icon="search" label={searchOpen&&!galleryOpen?'Close message search':'Search conversation'} aria-expanded={searchOpen} disabled={busy} onClick={()=>{if(searchOpen&&!galleryOpen)closeSearch();else{searchRequest.current?.abort();searching.current=true;syncRequest.current?.abort();setGalleryOpen(false);setSearchResult(null);setSearchBusy(false);setSearchOpen(true);setMenu(null)}}}/> }<Tool icon="refresh" label="Refresh latest messages" disabled={busy||loading||searchOpen} aria-busy={loading} onClick={()=>load('latest',null,true)}/></div></div>
    {searchOpen&&galleryOpen?<div className="cvchat-searchbar"><Icon name="file"/><strong>Shared files and images</strong><Tool icon="close" label="Close shared files" onClick={closeSearch}/></div>:searchOpen?<form className="cvchat-searchbar" onSubmit={search}><Icon name="search"/><input autoFocus value={searchText} maxLength={120} onChange={e=>setSearchText(e.target.value)} placeholder="Search message text or filenames" aria-label="Search messages"/>{wordSearch&&<select aria-label="Search mode" disabled={searchBusy} value={searchMode} onChange={e=>{setSearchMode(e.target.value);setSearchResult(null)}}><option value="literal">Exact text</option><option value="words">Indexed words</option></select>}<button disabled={searchBusy||!searchText.trim()}>Search</button><Tool icon="close" label="Close search" onClick={closeSearch}/></form>:<div className="cvchat-privacy"><span>Private conversation</span><span>•</span><span>Files up to 2 MB</span></div>}
    {!searchOpen&&<SyncNotice message={error} title="Conversation synchronization"/>}
    <div className="cvchat-timeline" ref={list} onScroll={e=>{if(searching.current)return;const el=e.currentTarget;atBottom.current=el.scrollHeight-el.scrollTop-el.clientHeight<100;if(atBottom.current){markRead();if(livePage.current&&state.current.latest_id>(state.current.messages.at(-1)?.id||0))sync()}}} onClick={e=>{if(!e.target.closest('.cvchat-msgtools'))setMenu(null)}}>
      {searchOpen?<><div className="cvchat-historyinfo">{searchBusy?'Searching…':searchResult?`Results for “${searchTerm.current}” · ${galleryOpen?'Shared attachments':searchResult.mode==='words'?'Indexed word search':searchResult.scanned+' messages checked in this window'}`:'Search indexed words or browse exact-text results in bounded windows.'}</div><AlertPopup message={searchError} error title="Search messages" onClose={()=>setSearchError('')}/>{searchResult&&!searchResult.messages.length&&<div className="cvchat-listnotice">{galleryOpen?'No shared files in this window.':'No matches in this window.'}{searchResult.next_before?' More history is available.':''}</div>}{searchResult?.messages.map(m=><MessageBubble key={m.id} user={user} m={m} mine={m.sender_id===user.id} userId={user.id} peerName={person.name} readOnly onJump={n=>{closeSearch();load('before',n+1)}}/>)}{searchResult?.next_before&&<button type="button" className="cvchat-pagebutton" disabled={searchBusy} onClick={()=>search(null,searchResult.next_before)}>{galleryOpen?'Browse older files':'Search older messages'} <Icon name="down" size={15}/></button>}</>:<>
      {view.has_older&&<button type="button" className="cvchat-pagebutton" disabled={loading||busy} onClick={()=>load('before',view.messages[0].id)}><Icon name="back" size={15}/> Older messages</button>}
      {loading&&!view.messages.length&&<div className="cvchat-historyinfo" role="status">Loading messages…</div>}{!loading&&!view.messages.length&&!visibleOutgoing.length&&<div className="cvchat-start"><Icon name="chat" size={30}/><h3>Start the conversation</h3><p>Say hello or share a file with {person.name}.</p></div>}
      {view.messages.map((m,i)=><React.Fragment key={m.id}>{(i===0||date(m.created_at)!==date(view.messages[i-1].created_at))&&<div className="cvchat-date"><span>{date(m.created_at)}</span></div>}<MessageBubble user={user} m={m} mine={m.sender_id===user.id} userId={user.id} peerName={person.name} menu={menu} readOnly={!!blocked} onMenu={setMenu} onReply={chooseReply} onEdit={chooseEdit} onCopy={copy} onDelete={async m=>{setMenu(null);if(await askConfirm('Delete this message for both participants?',{confirmLabel:'Delete message'})&&alive.current)mutate(m,'DELETE')}} onReact={(m,emoji)=>mutate(m,'PUT','/reaction',{emoji})}/></React.Fragment>)}
      {!view.has_newer&&livePage.current&&visibleOutgoing.map(row=><OutgoingBubble key={row.clientId} row={row} user={user} peerName={person.name}/>)}
      {view.has_newer&&last>0&&<button type="button" className="cvchat-pagebutton" disabled={loading||busy} onClick={()=>load('after',last)}>Newer messages <Icon name="next" size={15}/></button>}
      </>}
    </div>
    {!searchOpen&&(view.has_newer||view.latest_id>last)&&<div className="cvchat-jumplatest"><span>You're viewing earlier messages</span><button type="button" disabled={loading||busy} onClick={()=>load()}>Jump to latest <Icon name="down" size={15}/></button></div>}
    {!searchOpen&&queuedRows.length>0&&<div className="crm-queued-notice">{queuedRows.map(row=><div key={row.key}><span>{row.blocked?'Not sent (permission or validation blocked)':'Queued for reconnection'}: {short(row.body,70)}</span><button type="button" className="secondary" onClick={()=>removeQueued(row.key).then(()=>window.dispatchEvent(new Event('crm:outbox-changed'))).catch(e=>notify(e.message))}>Cancel</button></div>)}</div>}
    {!searchOpen&&blocked&&<div className="cvchat-privacy">This conversation is read-only. Sending and calling are unavailable.</div>}
    {!searchOpen&&!blocked&&(allowed(user,'chat.send')||editing)&&<form className={'cvchat-composer '+(drag?'is-dragging':'')} onSubmit={send} onDragOver={e=>{e.preventDefault();if(!busy&&!editing)setDrag(true)}} onDragLeave={e=>{if(!e.currentTarget.contains(e.relatedTarget))setDrag(false)}} onDrop={e=>{e.preventDefault();setDrag(false);if(e.dataTransfer.files.length>1){notify('Attach one file per message.');return}attach(e.dataTransfer.files[0])}}>
      {typing&&<div className="cvchat-typing"><i/><i/><i/> {person.name} is typing</div>}
      {(reply||editing)&&<div className="cvchat-draftquote"><Icon name={editing?'edit':'reply'}/><div><b>{editing?'Editing message':`Replying to ${reply.sender_id===user.id?'yourself':person.name}`}</b><small>{short((editing||reply).body||(editing||reply).attachment_name)}</small></div><Tool icon="close" label="Cancel reply or edit" disabled={busy} onClick={()=>{if(editing)setText(getDraft(user.id,peer.id));setEditing(null);setReply(null);pending.current=null}}/></div>}
      {file&&<div className="cvchat-draftfile">{preview?<img src={preview} alt="Selected image"/>:<Icon name="file" size={30}/>}<div><b>{file.name}</b><small>{size(file.size)} · Ready to send</small></div><Tool icon="close" label="Remove attachment" disabled={busy} onClick={()=>{setFile(null);pending.current=null}}/></div>}
      {emojiOpen&&<div className="cvchat-emoji"><div><strong>Emoji</strong><Tool icon="close" label="Close emojis" onClick={()=>setEmojiOpen(false)}/></div><div className="cvchat-emojigrid">{EMOJIS.map(x=><button type="button" key={x} title={x} onClick={()=>insertEmoji(x)}>{x}</button>)}</div></div>}
      <div className="cvchat-composecontrols"><Tool icon="smile" label="Choose emoji" disabled={busy} aria-expanded={emojiOpen} onClick={()=>setEmojiOpen(x=>!x)}/>{allowed(user,'chat.upload')&&<Tool icon="clip" label="Attach file (2 MB maximum)" disabled={busy||!!editing} onClick={()=>fileInput.current?.click()}/>}<input type="file" ref={fileInput} accept={ACCEPT} hidden onChange={e=>{attach(e.target.files[0]);e.target.value=''}}/><textarea ref={input} aria-label="Message" rows={2} maxLength={10000} disabled={busy} placeholder="Type a message…" value={text} onChange={e=>changeText(e.target.value)} onPaste={e=>{if(e.clipboardData.files.length){e.preventDefault();if(e.clipboardData.files.length===1)attach(e.clipboardData.files[0]);else notify('Attach one file per message.')}}} onKeyDown={e=>{if(e.key==='Enter'&&!e.shiftKey&&!e.nativeEvent.isComposing){e.preventDefault();e.currentTarget.form.requestSubmit()}}}/><button type="submit" className="cvchat-send" title={editing?'Save edit':'Send message'} aria-label={editing?'Save edit':'Send message'} disabled={busy||(!text.trim()&&!file)||!!editing&&!text.trim()}>{busy?<span className="cvchat-spinner"/>:<Icon name={editing?'check':'send'} size={21}/>}</button></div>
      <div className="cvchat-composehint"><span>{busy?'Saving edit…':drag?'Drop a file here':'Enter to send · Shift + Enter for a new line'}</span><span>{file?'1 file · ':''}Max 2 MB</span></div>
    </form>}
    {!searchOpen&&!allowed(user,'chat.send')&&!editing&&<div className="perm-readonly">Read-only chat: sending messages is disabled by your administrator.</div>}
  </section>;
}
