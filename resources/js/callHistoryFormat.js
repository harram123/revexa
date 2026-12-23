export const callStates={ringing:'Ringing',accepted:'Accepted / in progress',ended:'Ended',declined:'Declined',missed:'Missed',expired:'Disconnected / expired',cancelled:'Cancelled',failed:'Connection failed'};
export function durationLabel(seconds){
  if(seconds===null||seconds===undefined||!Number.isFinite(Number(seconds)))return '—';
  const n=Math.max(0,Math.floor(Number(seconds))),h=Math.floor(n/3600),m=Math.floor(n%3600/60),s=n%60;
  return (h?`${h}:`:'')+`${String(m).padStart(2,'0')}:${String(s).padStart(2,'0')}`;
}
// Date inputs represent local calendar days. Convert boundaries (including DST)
// to UTC; the API uses an exclusive upper bound, not 23:59:59 truncation.
export function historyQuery(filters,before=null){
  if(filters.from&&filters.to&&filters.from>filters.to)throw Error('End date must be on or after start date.');
  const p=new URLSearchParams({scope:filters.scope||'mine'});
  for(const k of ['kind','state','direction'])if(filters[k]&&(k!=='direction'||filters.scope!=='all'))p.set(k,filters[k]);
  const iso=d=>d.toISOString().replace(/\.\d{3}Z$/,'Z');
  if(filters.from)p.set('from',iso(new Date(`${filters.from}T00:00:00`)));
  if(filters.to){const d=new Date(`${filters.to}T00:00:00`);d.setDate(d.getDate()+1);p.set('until',iso(d));}
  if(before)p.set('before',before);
  return `/calls/history?${p}`;
}
