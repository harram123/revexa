// A single pending question prevents double submission. Closing never confirms.
export function createPopupController(){
  let current=null,settle=null,sequence=0;const listeners=new Set();
  const emit=()=>listeners.forEach(fn=>fn());
  function request(kind,message,options={}){
    if(current)return Promise.resolve(kind==='confirm'?false:null);
    return new Promise(resolve=>{settle=resolve;current={...options,kind,message:String(message),id:++sequence};emit()});
  }
  function finish(value,id=current?.id){if(!current||current.id!==id)return;const resolve=settle;current=null;settle=null;emit();resolve(value)}
  return {snapshot:()=>current,subscribe:fn=>{listeners.add(fn);return()=>listeners.delete(fn)},confirm:(message,options)=>request('confirm',message,options),prompt:(message,options)=>request('prompt',message,options),finish,cancel:(id=current?.id)=>{if(current&&current.id===id)finish(current.kind==='confirm'?false:null,id)}};
}
export const popup=createPopupController();
export const askConfirm=popup.confirm;
export const askText=popup.prompt;
