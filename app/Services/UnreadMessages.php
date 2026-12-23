<?php
namespace App\Services;
use App\Models\{User,Message};
final class UnreadMessages {
    public static function count(User $u):int|string {
        if(!$u->allowsWorkspace('messenger.access'))return 0;
        $n=Message::query()->where('recipient_id',$u->id)->whereNull('read_at')->whereNull('deleted_at')->whereIn('sender_id',User::query()->select('id')->where('status','active')->whereNull('deleted_at')->whereIn('role',CommunicationPolicy::peers($u->role)))->limit(1000)->pluck('id')->count();
        return $n>=1000?'999+':$n;
    }
}
