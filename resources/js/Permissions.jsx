import {RefreshButton,reportRefresh} from './RefreshNotice';
import {askConfirm} from './popupState';import {AlertPopup,SyncNotice} from './Popup';
import React,{useEffect,useRef,useState} from 'react';
import {api,peekRead,refreshRead} from './api';
import Avatar from './Avatar';
import {preview} from './workspacePermissions';
import './permissions.css';import Icon from './Icon';
const labelRole=()=> 'HR';
const same=(a,b)=>JSON.stringify(Object.entries(a||{}).sort())===JSON.stringify(Object.entries(b||{}).sort());
export default function Permissions({notify,route}){
  const initialId=new URLSearchParams(route?.split('?')[1]||'').get('user');
  const [tab,T]=useState(initialId?'users':'hr'),[catalog,C]=useState(null),[selected,S]=useState(initialId),[record,R]=useState(null),[draft,D]=useState({}),[busy,B]=useState(false),[loading,L]=useState(true),[error,E]=useState('');
  const [query,Q]=useState(''),[people,P]=useState({data:[]}),[peopleLoading,PL]=useState(false),[peopleError,PE]=useState('');
  const peopleReq=useRef(null),peoplePath=useRef(null),saving=useRef(false);
  const dirty=!!record&&!same(record.settings,draft),groups=[...new Set(catalog?.items.map(x=>x.group)||[])];
  const effective=record&&catalog?preview(catalog.items,record.editable,tab==='users'?{...record.role_settings,...record.department_settings}:{},draft,record.global_settings,'hr',catalog.calls_enabled!==false):{};
  const visibleKeys=(record?.editable||[]).filter(k=>catalog?.calls_enabled!==false||!k.startsWith('calls.'));
  const activeCount=visibleKeys.filter(k=>effective[k]).length;
  // Workspace-disabled calls remain hidden; existing stored values survive templates/reset.
  function template(values){D(current=>({...Object.fromEntries(Object.entries(current).filter(([k])=>!visibleKeys.includes(k))),...values}));}
  useEffect(()=>{const c=new AbortController();api('/permissions','GET',undefined,c.signal).then(C).catch(e=>{if(e.name!=='AbortError')E(e.message)}).finally(()=>{if(!c.signal.aborted)L(false)});return()=>c.abort()},[]);
  useEffect(()=>{
    if(!catalog)return;
    R(null);D({});E('');
    if(tab!=='users'){const r=catalog.roles[tab];R(r);D({...r.settings});L(false);return;}
    if(!selected){L(false);return;}
    const c=new AbortController();L(true);api('/permissions/users/'+encodeURIComponent(selected),'GET',undefined,c.signal).then(v=>{if(!c.signal.aborted){R(v);D({...v.settings})}}).catch(e=>{if(e.name!=='AbortError')E(e.message)}).finally(()=>{if(!c.signal.aborted)L(false)});return()=>c.abort();
  },[tab,selected,catalog]);
  function loadPeople(cursor=null){
    peopleReq.current?.abort();const c=new AbortController();peopleReq.current=c;PE('');
    const params=new URLSearchParams({q:query});params.set('role','hr');if(cursor)params.set('cursor',cursor);const path='/permissions/people?'+params;
    if(peoplePath.current!==path){const cached=peekRead(path);P(cached??{data:[]});PL(cached===undefined);peoplePath.current=cached===undefined?null:path;}else PL(false);
    api(path,'GET',undefined,c.signal).then(v=>{if(!c.signal.aborted){peoplePath.current=path;P(v)}}).catch(e=>{if(!c.signal.aborted&&e.name!=='AbortError'){PE(e.message);if(e.status===403||e.status===404){P({data:[]});peoplePath.current=null}}}).finally(()=>{if(!c.signal.aborted)PL(false)});
  }
  useEffect(()=>{if(tab!=='users')return;const t=setTimeout(()=>loadPeople(),250);return()=>{clearTimeout(t);peopleReq.current?.abort()}},[tab,query]);
  useEffect(()=>{if(!dirty)return;const f=e=>{e.preventDefault();e.returnValue=''};window.addEventListener('beforeunload',f);return()=>window.removeEventListener('beforeunload',f)},[dirty]);
  async function discard(){return !dirty||await askConfirm('Discard unsaved permission changes?',{confirmLabel:'Discard changes'});}
  async function chooseTab(v){if(busy||v===tab||!(await discard()))return;R(null);D({});E('');L(v!=='users');T(v);S(null);}
  async function choosePerson(id){if(busy||String(id)===String(selected)||!(await discard()))return;R(null);D({});E('');L(true);S(String(id));}
  function change(key,value){D(current=>{const v={...current};if(value==='inherit')delete v[key];else v[key]=value==='allow';return v})}
  async function reload(){if(saving.current||busy||!(await discard()))return;saving.current=true;try{B(true);E('');const next=await refreshRead('/permissions');C(next);reportRefresh('Permissions');}catch(e){E(e.message);reportRefresh('Permissions',e)}finally{saving.current=false;B(false)}}
  async function save(){
    if(saving.current||!record||!dirty)return;
    const individual=tab==='users',name=individual?record.user.name:`all ${labelRole(tab)} accounts (except individual overrides)`;
    if(!(await askConfirm(`Save permission changes for ${name}?`,{confirmLabel:'Save permissions'})))return;
    saving.current=true;B(true);E('');
    try{const path=individual?'/permissions/users/'+record.user.id:'/permissions/roles/'+tab;const v=await api(path,'PUT',{settings:draft,revision:record.revision,...(individual?{role_revision:record.role_revision}:{})});
      if(!individual)C(c=>({...c,roles:{...c.roles,[tab]:v}}));else{R(v);D({...v.settings})}notify('Permissions saved. Backend restrictions are now effective.');
    }catch(e){E(e.message)}finally{saving.current=false;B(false)}
  }
  return <div className="perm-page">
    <section className="panel perm-intro"><div><small>ACCESS CONTROL / ADMINISTRATION</small><h2><Icon name="shield"/> HR permissions</h2><p>Manage HR access only. Employee access and existing policies are preserved. Only Admin can edit HR permissions.</p></div><span className="perm-admin-tag">Admin only</span></section>
    <nav className="perm-tabs" aria-label="Permission scope">{[['hr','HR role defaults'],['users','Individual HR accounts']].map(([k,v])=><button type="button" key={k} className={tab===k?'is-active':'secondary'} disabled={busy} aria-pressed={tab===k} onClick={()=>chooseTab(k)}>{v}</button>)}</nav>
    <div className={'perm-workspace '+(tab==='users'?'with-people':'')}>
      {tab==='users'&&<section className="panel perm-people"><h2>Select HR account</h2><label>Search<input value={query} onChange={e=>Q(e.target.value)} placeholder="Name or email"/></label><SyncNotice message={peopleError} title="People lookup"/><div className="perm-person-list">{peopleLoading?<p>Loading people…</p>:people.data.map(u=><button key={u.id} disabled={busy} className={String(selected)===String(u.id)?'selected':''} onClick={()=>choosePerson(u.id)} aria-pressed={String(selected)===String(u.id)}><Avatar u={u}/><span><strong>{u.name}</strong><small>{u.email}</small><small>{labelRole(u.role)} · {u.status}</small></span></button>)}{!peopleLoading&&!people.data.length&&<p>No matching users.</p>}</div><div className="pager"><button className="secondary" disabled={peopleLoading||!people.prev_cursor} onClick={()=>loadPeople(people.prev_cursor)}>Previous</button><button className="secondary" disabled={peopleLoading||!people.next_cursor} onClick={()=>loadPeople(people.next_cursor)}>Next</button></div></section>}
      <section className="panel perm-editor">
        <AlertPopup message={error} error title="Permissions" onClose={()=>E('')}/>{!loading&&!record&&(tab!=='users'||!!selected||!catalog)&&<RefreshButton label="Refresh permissions" busy={busy} onClick={reload}/>}
        {loading?<p>Loading permissions…</p>:!record?<div className="perm-empty"><h2>{tab==='users'?'Choose an HR account':'Permissions unavailable'}</h2><p>{tab==='users'?'Select an HR account to edit individual permissions.':'Reload to try again.'}</p></div>:<>
          <div className="perm-editor-head"><div><h2>{tab==='users'?record.user.name:labelRole(tab)+' role defaults'}</h2><p>{tab==='users'?`${record.user.email} · ${labelRole(record.user.role)} · ${record.user.status}`:'Applies to existing and future users of this role unless individually overridden.'}</p></div><div className="perm-count"><strong>{activeCount} / {visibleKeys.length}</strong><small>Effective permissions</small></div></div>
          <div className="perm-note">{tab==='users'?'Inherit uses the current role setting. Allow or Deny overrides that action for this user. A disabled parent always blocks its dependent actions.':'Disabling a parent blocks dependent actions. Individual overrides can change role defaults. Employee permission settings are not editable here.'}</div>
          <div className="perm-tools"><button className="secondary" disabled={busy} onClick={()=>template(Object.fromEntries(visibleKeys.map(k=>[k,k==="messenger.access"||k==="chat.send"||k==="profile.edit"||k==="profile.photo"||k==="people.view"])))}>Basic access template</button><button className="secondary" disabled={busy} onClick={()=>template(Object.fromEntries(visibleKeys.map(k=>[k,true])))}>Allow all eligible</button><button className="secondary" disabled={busy} onClick={()=>template(Object.fromEntries(visibleKeys.map(k=>[k,false])))}>Deny all eligible</button><button className="secondary" disabled={busy} onClick={()=>template({})}>{tab==='users'?'Reset to role defaults':'Restore original defaults'}</button></div>
          {groups.filter(group=>group!=='Calls'||catalog.calls_enabled!==false).map(group=><div className="perm-group" key={group}><h3>{group}</h3>{catalog.items.filter(i=>i.group===group).map(i=>{const eligible=record.editable.includes(i.key),parentBlocked=i.parent&&!effective[i.parent],value=draft[i.key]===undefined?'inherit':draft[i.key]?'allow':'deny';return <div className="perm-row" key={i.key}><div><strong>{i.label}</strong><small>{!eligible?'Not available for this role':parentBlocked?'Blocked by parent permission':tab==='users'&&value==='inherit'?'Inherited from department / role':i.parent?'Requires parent access':'Module / action access'}</small></div><label className="perm-select"><span className="sr-only">{i.label}</span><select aria-label={i.label} disabled={busy||!eligible} value={eligible?value:'deny'} onChange={e=>change(i.key,e.target.value)}>{eligible&&<option value="inherit">{tab==='users'?'Inherit':'Default'}</option>}<option value="allow">Allow</option><option value="deny">Deny</option></select></label><span className={'perm-result '+(effective[i.key]?'on':'off')}><Icon size={14} name={effective[i.key]?'check':'ban'}/> {effective[i.key]?'Allowed':'Blocked'}</span></div>})}</div>)}
          <div className="perm-note">Login, dashboard, own profile viewing, password changes and existing account security remain available. Admin privileges cannot be edited here.</div>
          <div className="perm-save"><small>{dirty?'Unsaved changes':'All changes saved'}</small><button className="secondary" disabled={!dirty||busy} onClick={()=>D({...record.settings})}>Discard changes</button><button disabled={!dirty||busy} onClick={save}>{busy?'Saving…':'Save permissions'}</button></div>
        </>}
      </section>
    </div>
  </div>;
}
