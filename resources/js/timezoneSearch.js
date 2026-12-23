// Search aliases are conveniences only. The selected value is always a server IANA ID.
const aliases={
  'Asia/Karachi':'Pakistan PK Lahore Islamabad Rawalpindi Faisalabad Peshawar Quetta Multan Sialkot',
  'America/New_York':'USA US United States NYC New York Eastern Boston Miami Philadelphia Washington DC Atlanta ET EST EDT',
  'America/Chicago':'USA US United States Central Dallas Houston Austin CST CDT',
  'America/Denver':'USA US United States Mountain MST MDT',
  'America/Los_Angeles':'USA US United States Pacific California LA San Francisco Seattle PST PDT',
  'Pacific/Honolulu':'USA US United States Hawaii HST',
  'America/Phoenix':'USA US United States Arizona',
  'Europe/London':'UK United Kingdom Britain England Scotland Wales GMT BST Manchester Birmingham',
  'Asia/Dubai':'UAE United Arab Emirates Abu Dhabi Sharjah',
  'Asia/Kolkata':'India Delhi New Delhi Mumbai Bangalore Bengaluru Chennai Hyderabad IST Calcutta',
  'Asia/Dhaka':'Bangladesh Dacca',
  'Asia/Riyadh':'Saudi Arabia KSA Jeddah Mecca Makkah Medina',
  'Asia/Tokyo':'Japan JST Osaka',
  'Asia/Shanghai':'China Beijing Shenzhen Guangzhou',
  'Asia/Seoul':'South Korea Korea KST',
  'Australia/Sydney':'Australia NSW AEST AEDT',
  'America/Toronto':'Canada Ontario Ottawa',
  'Asia/Kathmandu':'Nepal Katmandu',
  'Europe/Paris':'France',
  'UTC':'GMT Universal Coordinated Universal Time Zulu'
};
const preferred=['UTC','Asia/Karachi','America/New_York','America/Chicago','America/Denver','America/Los_Angeles','Europe/London','Asia/Dubai'];
const normalize=v=>String(v??'').normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase().replace(/[^a-z0-9]+/g,' ').trim();
let names;try{names=new Intl.DisplayNames(['en'],{type:'region'})}catch{}
export function timezoneOptions(zones,selected){
  const map=new Map();
  for(const zone of Array.isArray(zones)?zones:[]){
    if(typeof zone?.id!=='string'||map.has(zone.id))continue;
    let country='';try{if(zone.country)country=names?.of(zone.country)||zone.country}catch{}
    const label=zone.id==='UTC'?'UTC':zone.id.split('/').slice(1).join(' / ').replaceAll('_',' ');
    const keywords=normalize([zone.id,label,country,zone.country,aliases[zone.id]].filter(Boolean).join(' '));
    map.set(zone.id,{id:zone.id,label,country,keywords});
  }
  if(selected&&!map.has(selected))map.set(selected,{id:selected,label:selected.replaceAll('_',' '),country:'',keywords:normalize(selected)});
  return [...map.values()].sort((a,b)=>{
    const rank=id=>id===selected?-2:preferred.includes(id)?preferred.indexOf(id):-1;
    const ra=rank(a.id),rb=rank(b.id);
    return (ra===-1?100:ra)-(rb===-1?100:rb)||a.id.localeCompare(b.id);
  });
}
export function searchTimezones(options,query){
  const q=normalize(query);if(!q)return options;
  const tokens=q.split(' ');
  return options.filter(option=>tokens.every(t=>option.keywords.includes(t))).map((option,i)=>{
    const id=normalize(option.id),label=normalize(option.label);
    const rank=id===q||label===q?0:label.startsWith(q)?1:id.startsWith(q)?2:label.includes(q)||id.includes(q)?3:4;
    return {option,rank,i};
  }).sort((a,b)=>a.rank-b.rank||a.i-b.i).map(x=>x.option);
}
