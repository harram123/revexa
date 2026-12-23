// Backend remains authoritative. The UI mirrors existing role ceilings and effective permissions.
export function allowed(user,key){
  if(key.startsWith('calls.')&&user?.permissions&&user.permissions[key]===false)return false;
  if(user?.role==='admin')return true;
  if(!['hr','employee'].includes(user?.role))return false;
  if(key.startsWith('people.')&&user.role!=='hr')return false;
  return user.permissions?user.permissions[key]===true:true;
}
export function permissionSignature(user){return JSON.stringify(Object.entries(user?.permissions||{}).sort(([a],[b])=>a.localeCompare(b)));}
export function preview(items,editable,roleSettings={},settings={},global={},role=null,callsEnabled=true){
  const supported=new Set(editable),result={};
  for(const {key} of items)result[key]=supported.has(key)&&(settings[key]??roleSettings[key]??true);
  const legacy={'attendance.view':'people.view','attendance.correct':'people.edit','attendance.export':'people.view','shift.view':'people.view','shift.assign':'people.edit','leave.view':'people.view','leave.approve':'people.edit','overtime.view':'people.view','overtime.approve':'people.edit'};
  if(role==='hr')for(const [key,old] of Object.entries(legacy))if(supported.has(key)&&!(key in settings)&&!(key in roleSettings))result[key]=!!result[old]&&global[old]!==false&&global['people.view']!==false&&!!result['people.view'];
  for(const {key,parent} of items)if(global[key]===false||(parent&&!result[parent])||(!callsEnabled&&key.startsWith('calls.')))result[key]=false;
  return result;
}
