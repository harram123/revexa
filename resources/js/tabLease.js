// Best-effort idle polling coordination. Never suppress a tab with an active call.
export function createTabLease(name,owner,ttl=18000){const id=globalThis.crypto?.randomUUID?.()||Math.random().toString(36),key='crm-lease:'+name+':'+owner;let storage=true;
  function claim(){if(!storage)return true;try{const current=JSON.parse(localStorage.getItem(key)||'null'),now=Date.now(),visible=!document.hidden;
    if(current&&current.id!==id&&current.until>now&&(current.visible||!visible))return false;
    localStorage.setItem(key,JSON.stringify({id,until:now+ttl,visible}));return JSON.parse(localStorage.getItem(key)||'null')?.id===id;
  }catch{storage=false;return true}}
  function release(){try{if(JSON.parse(localStorage.getItem(key)||'null')?.id===id)localStorage.removeItem(key)}catch{}}
  return {claim,release};
}
