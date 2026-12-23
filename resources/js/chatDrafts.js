// Drafts are scoped to the signed-in account and browser tab. Do not persist attachments,
// credentials, or message contents in localStorage. Clear all drafts when the account changes.
const drafts=new Map();let owner=null;
function key(user,peer){return `${user}:${peer}`}
export function getDraft(user,peer){if(owner!==user){drafts.clear();owner=user;}return drafts.get(key(user,peer))||''}
export function setDraft(user,peer,text){if(owner!==user){drafts.clear();owner=user;}const id=key(user,peer);if(!text){drafts.delete(id);return}drafts.delete(id);drafts.set(id,text.slice(0,10000));while(drafts.size>30)drafts.delete(drafts.keys().next().value)}
export function clearDrafts(){drafts.clear();owner=null;}
