import {Modal,AlertPopup,SyncNotice} from './Popup';import {askConfirm} from './popupState';
import {ScheduleFields,ScheduleDialog} from './ShiftSchedule';
import Icon,{StatusDot} from './Icon';
import React, {useCallback, useEffect, useRef, useState} from 'react';
import Avatar from './Avatar';
import {api,peekRead} from './api';import {allowed} from './workspacePermissions';import {navigate} from './navigation';
import './people.css';

const mailLabel = s => ({sent:'Email accepted by transport',queued:'Email queued',pending:'Email pending',not_configured:'SMTP not configured',failed:'Email delivery failed',superseded:'Invitation replaced'})[s] || 'Email not sent';
const statusLabel = s => ({active:'Active',inactive:'Inactive',suspended:'Suspended',invited:'Pending invitation',deleted:'Deleted',online:'Online now',blocked:'Inactive / suspended'})[s] || s;
const canChangeStatus = u => ['active','inactive','suspended'].includes(u.status);

function ActionIcon({label,icon,tone="",disabled,onClick}) {return <button type="button" className={`secondary people-icon-action ${tone}`} title={label} aria-label={label} disabled={disabled} onClick={onClick}><Icon name={icon}/></button>;}
function Dialog({title,children,close,busy=false}) {return <Modal title={title} onClose={close} busy={busy}>{children}</Modal>;}
function InvitationLink({result,close}) {
  const input=useRef(null),[copyStatus,C]=useState('');
  const url=result.invite_url;
  async function copy(){
    try{if(!navigator.clipboard?.writeText)throw Error();await navigator.clipboard.writeText(url);C('Link copied.');}
    catch{input.current?.focus();input.current?.select();C('Press Ctrl+C (or long-press Copy) to copy the selected link.');}
  }
  return <Dialog title="Password setup link" close={close}>
    <div className="people-invite-person"><Avatar u={result.user}/><div><strong>{result.user?.name}</strong><small>{result.user?.email}</small></div></div>
    <p>{mailLabel(result.email_status)}. You can also share the setup link manually.</p>
    <label>Single-use activation link<input ref={input} readOnly value={url} onFocus={e=>e.target.select()} aria-label="Activation link"/></label>
    <div className="actions people-link-actions"><button type="button" onClick={copy}><Icon name="copy"/> Copy link</button><a className="people-open-link secondary" href={url} target="_blank" rel="noopener noreferrer"><Icon name="link"/> Open password setup</a></div>
    {copyStatus&&<small role="status">{copyStatus}</small>}
    <div className="people-invite-note"><strong>Private link</strong><p>Expires {new Date(result.invite_expires_at).toLocaleString()}. Share only with the intended person. Creating a new invitation invalidates this link. Setting a password activates the account.</p></div>
    <div className="actions"><button type="button" className="secondary" onClick={close}>Done</button></div>
  </Dialog>;
}

const peoplePath=(q,status,role,cursor)=>{const params=new URLSearchParams({cursor_mode:'1',q});if(status)params.set('status',status);if(role)params.set('role',role);if(cursor)params.set('cursor',cursor);return '/people?'+params;};
export default function People({user,notify,Pager,route=''}) {
  const filters=new URLSearchParams(route.split('?')[1]||'');
  const initialStatus=['active','inactive','suspended','invited','online','blocked',...(user.role==='admin'?['deleted']:[])].includes(filters.get('status'))?filters.get('status'):'';
  const initialRole=['hr','employee'].includes(filters.get('role'))&&user.role==='admin'?filters.get('role'):'';
  const initialPath=peoplePath('',initialStatus,initialRole,null);
  const [data,S]=useState(()=>peekRead(initialPath)??{data:[]}),[q,Q]=useState(''),[status,Status]=useState(initialStatus),[role,Role]=useState(initialRole);
  const [schedulePerson,setSchedulePerson]=useState(null),[newRole,setNewRole]=useState('employee');
  const [dialog,D]=useState(null),[invite,I]=useState(null),[busy,B]=useState(false),[listBusy,LB]=useState(()=>peekRead(initialPath)===undefined),[error,E]=useState(''),[listError,ListError]=useState('');
  const req=useRef(null),loadedPath=useRef(peekRead(initialPath)!==undefined?initialPath:null),activeCursor=useRef(null),action=useRef(false),[selected,Select]=useState([]),[bulkResults,BR]=useState([]);
  useEffect(()=>Select([]),[q,status,role,data.current_page,data.prev_cursor,data.next_cursor]);
  const canDelete=user.role==='admin',trash=status==='deleted',canSelect=!trash&&(canDelete||allowed(user,'people.status')||allowed(user,'people.resend'));
  const toggle=id=>Select(v=>v.includes(id)?v.filter(x=>x!==id):[...v,id]);
  async function bulkStatus(next){if(!selected.length||action.current||!(await askConfirm(`${next==='active'?'Activate':'Deactivate'} ${selected.length} selected accounts?`)))return;await run(async()=>{const results=[];for(const id of selected){try{await api('/people/'+id,'PATCH',{status:next});results.push({id,ok:true})}catch(e){results.push({id,ok:false,error:e.message})}}BR(results);Select([]);load(activeCursor.current);notify(`${results.filter(x=>x.ok).length} accounts updated; ${results.filter(x=>!x.ok).length} failed.`)})}
  async function bulkDelete(){if(!canDelete||!selected.length||action.current||!(await askConfirm(`Delete ${selected.length} selected accounts? Sign-in will be blocked and accounts moved to Deleted users. Messages and call history remain.`)))return;await run(async()=>{const result=await api('/people/bulk-delete','POST',{ids:selected});Select([]);BR([]);load(activeCursor.current);notify(`${result.deleted} accounts moved to Deleted users.`)})}
  async function bulkInvite(){if(selected.length>10){notify('Select up to 10 pending invitations per batch.');return}if(!selected.length||action.current||!(await askConfirm(`Renew invitation links for ${selected.length} selected accounts?`)))return;await run(async()=>{const results=[];for(const id of selected){try{const v=await api('/people/'+id+'/resend','POST');results.push({id,ok:true,url:v.invite_url,status:v.email_status})}catch(e){results.push({id,ok:false,error:e.message})}}BR(results);Select([]);load(activeCursor.current);notify('Invitation results are shown below. Keep setup links private.')})}
  const load=useCallback((cursor=null,background=false)=>{
    if(background&&(req.current||action.current||document.hidden||!navigator.onLine))return;
    req.current?.abort();const c=new AbortController();req.current=c;const path=peoplePath(q,status,role,cursor);
    if(loadedPath.current!==path){const cached=peekRead(path);S(cached??{data:[]});LB(cached===undefined);loadedPath.current=cached!==undefined?path:null;}else LB(false);
    return api(path,'GET',undefined,c.signal).then(v=>{if(req.current===c){activeCursor.current=cursor;loadedPath.current=path;S(v);ListError('');Select(old=>{const next=old.filter(id=>v.data.some(row=>row.id===id));return next.length===old.length?old:next})}}).catch(e=>{if(e.name!=='AbortError'&&req.current===c){if(e.status===403||e.status===404){loadedPath.current=null;S({data:[]});Select([]);}if(!background)notify(e.message);else ListError(e.message)}}).finally(()=>{if(req.current===c){req.current=null;LB(false)}});
  },[q,status,role,notify]);
  useEffect(()=>{activeCursor.current=null;const t=setTimeout(()=>load(null),250);return()=>{clearTimeout(t);req.current?.abort();req.current=null}},[load]);
  useEffect(()=>{const check=()=>load(activeCursor.current,true);const timer=setInterval(check,60000);const resume=()=>{if(!document.hidden)check()};document.addEventListener('visibilitychange',resume);window.addEventListener('online',resume);return()=>{clearInterval(timer);document.removeEventListener('visibilitychange',resume);window.removeEventListener('online',resume)}},[load]);
  function open(d){if(action.current)return;E('');setNewRole(d.person?.role||'employee');D(d);}
  function close(){if(action.current)return;D(null);E('');}
  async function run(task){
    if(action.current)return;action.current=true;B(true);E('');
    try{await task();}catch(e){if(dialog)E(e.message);else notify(e.message);}finally{action.current=false;B(false);}
  }
  async function submitEdit(e){
    e.preventDefault();const d=Object.fromEntries(new FormData(e.currentTarget)),person=dialog.person;
    if(d.schedule_json){d.schedule=JSON.parse(d.schedule_json);delete d.schedule_json;}
    await run(async()=>{
      const v=person.id?await api('/people/'+person.id,'PATCH',d):await api('/people','POST',d);
      D(null);if(person.id||!v.invite_url)notify(person.id?'Profile updated.':'Profile created. '+mailLabel(v.email_status));
      if(!person.id&&v.invite_url)I(v);load(activeCursor.current);
    });
  }
  async function submitAction(e){
    e.preventDefault();const d=dialog;const form=Object.fromEntries(new FormData(e.currentTarget));
    await run(async()=>{
      if(d.kind==='status'){
        await api('/people/'+d.person.id,'PATCH',{status:d.next});
        notify(d.person.name+(d.next==='active'?' activated.':' deactivated.'));
      }else if(d.kind==='delete'){
        await api('/people/'+d.person.id,'DELETE');notify(d.person.name+' moved to Deleted users.');
      }else if(d.kind==='restore'){
        const v=await api('/people/'+d.person.id+'/restore','POST');notify(v.user.status==='invited'?'Account restored. Generate a new invitation to activate it.':'Account restored as inactive. Activate separately to allow login.');
      }else if(d.kind==='resend'){
        const v=await api('/people/'+d.person.id+'/resend','POST');if(v.invite_url)I(v);else notify(mailLabel(v.email_status));
      }else if(d.kind==='revoke'){
        await api('/people/'+d.person.id+'/revoke-sessions','POST',{current_password:form.current_password});notify('All sessions revoked for '+d.person.name);
      }
      D(null);load(activeCursor.current);
    });
  }
  const person=dialog?.person;
  const title=dialog?.kind==='status'?(dialog.next==='active'?'Activate ':'Deactivate ')+person.name+'?':dialog?.kind==='resend'?'Generate new invitation?':dialog?.kind==='revoke'?'Sign out '+person.name+'?':dialog?.kind==='delete'?'Delete '+person.name+'?':dialog?.kind==='restore'?'Restore '+person.name+'?':dialog?.kind==='view'?'User details':null;
  return <section className="panel people-panel">
    <div className="enterprise-section-head"><div><small className="enterprise-kicker">WORKFORCE DIRECTORY</small><h2>Team members</h2><p>Manage employee accounts, roles and invitations.</p></div><span className="enterprise-count">{data.data.length} on this page</span></div><div className="toolbar people-toolbar"><div className="people-filters"><label>Search people<input placeholder="Name or email" value={q} onChange={e=>Q(e.target.value)}/></label><label>Account status<select aria-label="Account status" value={status} onChange={e=>Status(e.target.value)}><option value="">All statuses</option>{['active','online','blocked','inactive','invited','suspended',...(canDelete?['deleted']:[])].map(s=><option key={s} value={s}>{s==='deleted'?'Deleted users':statusLabel(s)}</option>)}</select></label>{canDelete&&<label>Role<select aria-label="Role" value={role} onChange={e=>Role(e.target.value)}><option value="">All staff</option><option value="employee">Employee</option><option value="hr">HR</option></select></label>}</div>{allowed(user,'people.invite')&&<button disabled={busy} onClick={()=>open({kind:'edit',person:{role:'employee'}})}><Icon name="plus"/> Add person</button>}</div>
    {canSelect&&<div className="crm-bulk"><strong>{selected.length} selected</strong><button className="secondary" type="button" disabled={busy} onClick={()=>Select(data.data.map(u=>u.id))}>Select page</button><button className="secondary" type="button" onClick={()=>Select([])} disabled={busy||!selected.length}>Clear</button>{allowed(user,'people.status')&&<><ActionIcon label="Activate selected accounts" icon="check" tone="people-activate" disabled={busy||!selected.length} onClick={()=>bulkStatus('active')}/><ActionIcon label="Deactivate selected accounts" icon="ban" tone="people-deactivate" disabled={busy||!selected.length} onClick={()=>bulkStatus('inactive')}/></>}{allowed(user,'people.resend')&&<button className="secondary" disabled={busy||!selected.length||data.data.some(u=>selected.includes(u.id)&&u.status!=='invited')} onClick={bulkInvite}><Icon name="mail"/> Renew invitations</button>}{canDelete&&<button type="button" className="secondary people-deactivate" disabled={busy||!selected.length} onClick={bulkDelete}><Icon name="trash"/> Bulk delete</button>}</div>}{!dialog&&error&&<p className="people-error" role="alert">{error}</p>}<SyncNotice message={listError} title="People synchronization"/>{trash&&<p className="people-invite-note">Deleted accounts retain their historical messages and calls. Restore an account here before reactivating it.</p>}
    {bulkResults.length>0&&<section className="panel"><h2>Bulk results</h2>{bulkResults.map(x=><div key={x.id}><strong>ID {x.id}: {x.ok?(x.status||'Updated'):x.error}</strong>{x.url&&<><input readOnly value={x.url} onFocus={e=>e.target.select()}/><small>Private single-use link. Select and copy to share.</small></>}</div>)}<button className="secondary" onClick={()=>BR([])}>Dismiss results</button></section>}
    <div className="tableScroll"><table className="people-table"><thead><tr>{['Name','Role','Department','Status','Actions'].map(s=><th key={s}>{s}</th>)}</tr></thead><tbody>
      {data.data.map(u=><tr key={u.id}><td><div className="person">{canSelect&&<input type="checkbox" aria-label={'Select '+u.name} checked={selected.includes(u.id)} onChange={()=>toggle(u.id)} disabled={busy}/>}<Avatar u={u}/><div><strong>{u.name}</strong><small>{u.email} · ID {u.id}</small></div></div></td><td className="people-role">{u.role}</td><td>{u.department||'—'}</td><td><span className={'people-status-icon '+(u.deleted_at?'deleted':u.status)} title={statusLabel(u.deleted_at?'deleted':u.status)} role="img" aria-label={statusLabel(u.deleted_at?'deleted':u.status)}><Icon name={u.deleted_at?'trash':u.status==='active'?'check':u.status==='invited'?'mail':'ban'}/></span>{u.status==='active'&&<small className="people-presence"><StatusDot live={!!u.last_seen_at&&Date.now()-Date.parse(u.last_seen_at)<90000} tone={u.last_seen_at&&Date.now()-Date.parse(u.last_seen_at)<90000?'green':'neutral'}/>{u.last_seen_at&&Date.now()-Date.parse(u.last_seen_at)<90000?'Online now':'Offline'}</small>}{u.status==='invited'&&u.mail_status&&<small className="mail-status">{mailLabel(u.mail_status)}</small>}</td><td><div className="people-row-actions">
        <ActionIcon label="View user details" icon="eye" disabled={busy} onClick={()=>open({kind:'view',person:u})}/>
        {trash?<ActionIcon label="Restore deleted account" icon="restore" tone="people-activate" disabled={busy} onClick={()=>open({kind:'restore',person:u})}/>:<>
          {u.role==='employee'&&allowed(user,'shift.assign')&&<ActionIcon label="Manage shift schedule" icon="clock" disabled={busy} onClick={()=>setSchedulePerson(u)}/>}
          {allowed(user,'people.edit')&&<ActionIcon label="Edit user" icon="edit" disabled={busy} onClick={()=>open({kind:'edit',person:u})}/>}
          {canDelete&&u.role==='hr'&&<ActionIcon label="HR permissions" icon="shield" disabled={busy} onClick={()=>navigate('/permissions?user='+u.id)}/>}
          {allowed(user,'people.status')&&canChangeStatus(u)&&<ActionIcon label={u.status==='active'?'Active — click to deactivate':'Inactive — click to activate'} icon={u.status==='active'?'ban':'check'} tone={u.status==='active'?'people-deactivate':'people-activate'} disabled={busy} onClick={()=>open({kind:'status',person:u,next:u.status==='active'?'inactive':'active'})}/>}
          {allowed(user,'people.resend')&&u.status==='invited'&&<ActionIcon label="Resend / new invitation link" icon="mail" disabled={busy} onClick={()=>open({kind:'resend',person:u})}/>}
          {allowed(user,'people.revoke')&&u.status==='active'&&<ActionIcon label="Sign out devices" icon="logout" disabled={busy} onClick={()=>open({kind:'revoke',person:u})}/>}
          {canDelete&&<ActionIcon label="Delete account" icon="trash" tone="people-deactivate" disabled={busy} onClick={()=>open({kind:'delete',person:u})}/>}
        </>}

      </div></td></tr>)}
      {!listBusy&&loadedPath.current!==null&&!data.data.length&&<tr><td colSpan={5} className="people-empty">No people match your filters.</td></tr>}
    </tbody></table></div><Pager data={data} load={load} busy={listBusy}/>
    {dialog?.kind==='edit'&&<Dialog title={person.id?'Edit profile':'Invite a person'} close={close} busy={busy}><form className="people-modal-form" onSubmit={submitEdit}>
      {['name',...(!person.id?['email']:[]),'department','designation','phone'].map(k=><label key={k}>{k}<input name={k} defaultValue={person[k]||''} type={k==='email'?'email':'text'} required={['name','email'].includes(k)} maxLength={k==='email'?190:k==='phone'?40:150}/></label>)}
      <label>Employee / staff code<input name="employee_code" defaultValue={person.employee_code||''} maxLength={40}/></label><label>Joining date<input type="date" name="joining_date" defaultValue={person.joining_date||''}/></label>{(person.id?person.role:newRole)==='employee'&&<label>Manager user ID (optional)<input type="number" min="1" name="manager_id" defaultValue={person.manager_id||''}/></label>}
      {!person.id&&<><label>Role<select aria-label="Role" name="role" value={newRole} onChange={e=>setNewRole(e.target.value)}><option value="employee">Employee</option>{user.role==='admin'&&<option value="hr">HR</option>}</select></label>{newRole==='employee'&&allowed(user,'shift.assign')&&<ScheduleFields optional/>}<p>An invitation email will be attempted and a private password-setup link will be displayed, even if email delivery is unavailable.</p></>}
      <AlertPopup message={error} error title="Unable to complete action" onClose={()=>E('')}/>
      <div className="actions"><button type="button" className="secondary" disabled={busy} onClick={close}>Cancel</button><button disabled={busy}>{busy?'Saving…':person.id?'Save changes':'Send invite & generate link'}</button></div>
    </form></Dialog>}
    {dialog?.kind==='view'&&<Dialog title="User details" close={close} busy={busy}><div className="people-invite-person"><Avatar u={person}/><div><strong>{person.name}</strong><small>{person.email}</small></div></div><dl className="people-detail-list">{[['User ID',person.id],['Role',person.role],['Account status',statusLabel(person.deleted_at?'deleted':person.status)],['Department',person.department],['Designation',person.designation],['Employee code',person.employee_code],['Joining date',person.joining_date],['Manager ID',person.manager_id],['Phone',person.phone],['Last seen',person.last_seen_at?new Date(person.last_seen_at).toLocaleString():null]].map(([k,v])=><React.Fragment key={k}><dt>{k}</dt><dd>{v||'—'}</dd></React.Fragment>)}</dl>{canDelete&&<button type="button" className="secondary" onClick={()=>{close();navigate('/dashboard?chat_user='+person.id)}}><Icon name="chart"/> View message activity</button>}<div className="actions"><button type="button" className="secondary" onClick={close}>Close</button></div></Dialog>}
    {dialog&&!['edit','view'].includes(dialog.kind)&&<Dialog title={title} close={close} busy={busy}><form className="people-modal-form" onSubmit={submitAction}>
      {dialog.kind==='status'&&<p>{dialog.next==='active'?'This restores login and permitted chat/call access. The existing password and security settings remain unchanged.':'This blocks login and revokes current sessions. The account, messages, call history and attachments will not be deleted.'}</p>}
      {dialog.kind==='delete'&&<p>This moves the account to Deleted users, blocks login, revokes sessions and invalidates invitation/reset links. Past chats, calls and attachments remain. Admin can restore it later.</p>}
      {dialog.kind==='restore'&&<p>The account will return to People without automatically granting login access. Activate it or generate a new password setup link afterwards.</p>}
      {dialog.kind==='resend'&&<p>The current unused link for {person.email} will be invalidated. A new 48-hour link will be generated and another invitation email attempted.</p>}
      {dialog.kind==='revoke'&&<><p>This ends their current sessions, without deleting messages or changing account status.</p><label>Your password<input required name="current_password" type="password" autoComplete="current-password"/></label></>}
      <AlertPopup message={error} error title="Unable to complete action" onClose={()=>E('')}/>
      <div className="actions"><button type="button" className="secondary" disabled={busy} onClick={close}>Cancel</button><button className={(dialog.kind==='delete'||dialog.kind==='status'&&dialog.next==='inactive')?'people-danger-button':''} disabled={busy}>{busy?'Please wait…':dialog.kind==='status'?(dialog.next==='active'?'Activate':'Deactivate'):dialog.kind==='resend'?'Generate & send':dialog.kind==='delete'?'Delete account':dialog.kind==='restore'?'Restore account':'Sign out devices'}</button></div>
    </form></Dialog>}
    {schedulePerson&&<ScheduleDialog person={schedulePerson} close={()=>setSchedulePerson(null)} notify={notify}/>}
    {invite&&<InvitationLink result={invite} close={()=>{I(null);load(activeCursor.current);}}/>}
  </section>;
}
