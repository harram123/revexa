import {api,getUserId} from './api';
import {SendQueue} from './sendQueue';
export const outgoingMessages=new SendQueue({
  sessionMatches:owner=>getUserId()!=null&&String(getUserId())===String(owner),
  send:(row,signal,onProgress)=>{
    const path='/chat/'+row.peer;
    if(!row.file)return api(path,'POST',{client_id:row.clientId,body:row.body,...(row.reply?{reply_id:row.reply.id}:{})},signal);
    const data=new FormData();data.append('client_id',row.clientId);if(row.body)data.append('body',row.body);data.append('attachment',row.file);if(row.reply)data.append('reply_id',row.reply.id);
    return api(path,'POST',data,signal,onProgress);
  },
  onSent:message=>window.dispatchEvent(new CustomEvent('crm:chat-changed',{detail:{kind:'message',peer:message.recipient_id}}))
});
