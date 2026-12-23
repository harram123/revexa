import React,{useId,useLayoutEffect,useRef,useState,useSyncExternalStore} from 'react';
import {createPortal} from 'react-dom';
import {popup} from './popupState';
import './popup.css';

// Native modal top layer supplies keyboard focus containment, background inertness
// and focus restoration even when a validation alert is opened above a form.
export function Modal({title,children,onClose,busy=false,className='',kind='dialog'}){
  const node=useRef(null),titleId=useId();
  useLayoutEffect(()=>{const el=node.current;if(!el)return;el.showModal();return()=>{if(el.open)el.close()}},[]);
  const close=()=>{if(!busy)onClose?.()};
  return createPortal(<dialog ref={node} className="crm-dialog-shell" role={kind} aria-modal="true" aria-labelledby={titleId} onCancel={e=>{e.preventDefault();e.stopPropagation();if(e.target===node.current)close()}} onClick={e=>e.stopPropagation()}><section className={'panel modal people-modal crm-popup '+className}><div className="crm-popup-header"><h2 id={titleId}>{title}</h2><button type="button" className="secondary crm-popup-close" aria-label="Close popup" title="Close" onClick={close} disabled={busy}><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button></div>{children}</section></dialog>,document.body);
}
export function AlertPopup({message,onClose,title='VMA SERVICES',error=false}){
  if(!message)return null;
  return <Modal title={title} onClose={onClose} kind="alertdialog" className={'crm-message-popup '+(error?'is-error':'')}><div className="crm-popup-message">{message}</div><div className="actions"><button type="button" autoFocus onClick={onClose}>OK</button></div></Modal>;
}
function Question({question}){
  const [text,setText]=useState('');const isPrompt=question.kind==='prompt';const cancel=()=>popup.cancel(question.id);
  return <Modal title={question.title||(isPrompt?'Enter a reason':'Confirm action')} onClose={cancel} kind="alertdialog" className="crm-message-popup"><form className="crm-popup-form" onSubmit={e=>{e.preventDefault();if(isPrompt&&(text.trim().length<(question.minLength||1)||text.trim().length>(question.maxLength||2000)))return;popup.finish(isPrompt?text.trim():true,question.id)}}><p className="crm-popup-message">{question.message}</p>{isPrompt&&<label>{question.label||'Reason'}<textarea autoFocus required minLength={question.minLength||1} maxLength={question.maxLength||2000} rows={4} value={text} onChange={e=>setText(e.target.value)}/></label>}<div className="actions"><button type="button" className="secondary" autoFocus={!isPrompt} onClick={cancel}>Cancel</button><button type="submit" disabled={isPrompt&&text.trim().length<(question.minLength||1)}>{question.confirmLabel||(isPrompt?'Submit':'Confirm')}</button></div></form></Modal>;
}
export function PopupHost(){const question=useSyncExternalStore(popup.subscribe,popup.snapshot,popup.snapshot);return question?<Question key={question.id} question={question}/>:null;}

// Polling failures are not modal: a repeated offline/429 error must not interrupt
// typing, an open form or a confirmation. Keep the error state for safety checks.
export function SyncNotice({message,children,title='Background sync',className=''}){
  const [dismissed,D]=useState(null);
  useLayoutEffect(()=>{if(!message)D(null)},[message]);
  if(!message||dismissed===message)return null;
  return <div role="alert" className={'crm-sync-notice '+className}><div className="crm-sync-content"><strong>{title}</strong><span>{message}</span>{children}</div><button type="button" className="secondary crm-popup-close" title="Dismiss notice" aria-label="Dismiss notice" onClick={()=>D(message)}>×</button></div>;
}
