// UUIDs are generated only with cryptographic randomness; legacy browsers can use the locked API without a receipt.
export function attendanceRequestId(crypto=globalThis.crypto){
  if(crypto?.randomUUID)return crypto.randomUUID();
  if(!crypto?.getRandomValues)return null;
  const b=crypto.getRandomValues(new Uint8Array(16));b[6]=(b[6]&15)|64;b[8]=(b[8]&63)|128;
  const h=Array.from(b,x=>x.toString(16).padStart(2,'0')).join('');
  return `${h.slice(0,8)}-${h.slice(8,12)}-${h.slice(12,16)}-${h.slice(16,20)}-${h.slice(20)}`;
}
export function isAmbiguousAttendanceError(e){return e?.name!=='AbortError'&&(!e?.status||e.status>=500||e.status===200);}
