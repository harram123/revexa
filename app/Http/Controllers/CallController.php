<?php
namespace App\Http\Controllers;

use App\Events\ChatChanged;
use App\Models\CrmCall;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CallController
{
    private function device(Request $r): string {
        $r->validate(['device'=>'required|string|regex:/^[a-f0-9]{64}$/D']);
        return hash('sha256',$r->input('device'));
    }
    private function participants(CrmCall $call, User $user): ?User {
        $other = User::find($call->caller_id===$user->id?$call->callee_id:$call->caller_id);
        return $other && $user->canChat($other) && $user->allowsWorkspace('calls.'.$call->kind) && $other->allowsWorkspace('calls.'.$call->kind) ? $other : null;
    }
    private function owned(CrmCall $c, int $id, string $device): bool {
        $expected=$c->caller_id===$id?$c->caller_device:$c->callee_device;
        return is_string($expected) && hash_equals($expected,$device);
    }
    private function data(CrmCall $c, User $u, string $device, ?User $peer=null): array {
        $own=$this->owned($c,$u->id,$device);
        $incoming=$c->callee_id===$u->id;
        return ['id'=>$c->id,'kind'=>$c->kind,'state'=>$c->state,'incoming'=>$incoming,'owned'=>$own,
            'generation'=>(int)$c->negotiation,'connected_at'=>$c->connected_at?->toISOString(),'peer'=>$peer?['id'=>$peer->id,'name'=>$peer->name,'profile_photo_url'=>$peer->profile_photo_url]:null,
            'offer'=>$own&&$incoming&&$c->state==='accepted'?$c->offer:null,
            'answer'=>$own&&!$incoming&&$c->state==='accepted'?$c->answer:null];
    }
    private function wake(CrmCall $c): void {
        \App\Services\RealtimeSignal::send([$c->caller_id,$c->callee_id],'call');
    }
    public function ice(Request $r) {
        abort_unless(config('crm.calls_enabled',false),403,'Calling is disabled by workspace configuration.');
        abort_unless($r->user()->allowsWorkspace('calls.voice')||$r->user()->allowsWorkspace('calls.video'),403,'Calling is disabled.');
        $servers=[];
        $stun=config('crm_calls.stun');
        if ($stun) $servers[]=['urls'=>$stun];
        $turn=config('crm_calls.turn'); $secret=config('crm_calls.turn_secret');
        if ($turn && $secret) {
            // coturn REST credentials are short-lived, generated for the signed-in user only.
            $username=(now()->addHours(4)->timestamp).':'.$r->user()->id;
            $servers[]=['urls'=>$turn,'username'=>$username,'credential'=>base64_encode(hash_hmac('sha1',$username,$secret,true))];
        }
        return response()->json(['iceServers'=>$servers]);
    }
    public function start(Request $r) {
        abort_unless(config('crm.calls_enabled',false),403,'Calling is disabled by workspace configuration.');
        $device=$this->device($r);$v=$r->validate(['peer_id'=>'required|integer|min:1','kind'=>'required|in:voice,video','id'=>'required|uuid']);
        $uid=$r->user()->id;$pid=(int)$v['peer_id'];
        abort_if($uid===$pid,403);abort_unless($r->user()->allowsWorkspace('calls.'.$v['kind']),403,'Calling is disabled.');
        [$call,$peer,$created]=DB::transaction(function() use($uid,$pid,$v,$device){
            // Ordered user locks serialize overlapping call starts, including crossed calls.
            $users=User::whereIn('id',[$uid,$pid])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $me=$users->get($uid);$peer=$users->get($pid);abort_unless($me&&$peer&&$me->canChat($peer)&&$me->allowsWorkspace('calls.'.$v['kind'])&&$peer->allowsWorkspace('calls.'.$v['kind']),403,'Calling is unavailable for one of the participants.');
            $existing=CrmCall::find($v['id']);
            if($existing){abort_unless($existing->caller_id===$uid&&$existing->callee_id===$pid&&$this->owned($existing,$uid,$device),409,'Call already exists.');return [$existing,$peer,false];}
            $busy=CrmCall::open()->where(fn($q)=>$q->whereIn('caller_id',[$uid,$pid])->orWhereIn('callee_id',[$uid,$pid]))->orderBy('id')->lockForUpdate()->get();
            foreach($busy as $c){if(!$c->expire())abort(409,'One of the participants is already in a call.');}
            $c=CrmCall::create(['id'=>$v['id'],'caller_id'=>$uid,'callee_id'=>$pid,'kind'=>$v['kind'],'state'=>'ringing','caller_device'=>$device,'caller_seen'=>now(),'connection_tracking'=>true,'ring_until'=>now()->addSeconds(50)]);
            return [$c,$peer,true];
        },3);
        if($created)$this->wake($call);
        return response()->json(['call'=>$this->data($call,$r->user(),$device,$peer)],$created?201:200);
    }
    public function poll(Request $r) {
        abort_unless(config('crm.calls_enabled',false),403,'Calling is disabled by workspace configuration.');
        $device=$this->device($r);$v=$r->validate(['id'=>'nullable|uuid']);$u=$r->user();
        // Indexed discovery never loads the message history or old call history.
        $id=$v['id']??CrmCall::open()->forUser($u->id)->orderByDesc('created_at')->value('id');
        if(!$id)return response()->json(['call'=>null]);
        $result=DB::transaction(function() use($id,$u,$device){
            $c=CrmCall::forUser($u->id)->whereKey($id)->lockForUpdate()->first();
            if(!$c)return null;
            $peer=$this->participants($c,$u);
            if(in_array($c->state,['ringing','accepted'],true)){
                if(!$peer)$c->finish('ended');
                elseif(!$c->expire()&&$this->owned($c,$u->id,$device)){
                    $column=$c->caller_id===$u->id?'caller_seen':'callee_seen';
                    if(!$c->{$column}||$c->{$column}->lt(now()->subSeconds(10)))$c->forceFill([$column=>now()])->save();
                }
            }
            if(!$peer)return null;
            return $this->data($c,$u,$device,$peer);
        },3);
        return response()->json(['call'=>$result]);
    }
    public function action(Request $r,string $id) {
        abort_unless(config('crm.calls_enabled',false),403,'Calling is disabled by workspace configuration.');
        $device=$this->device($r);$u=$r->user();
        $v=$r->validate(['action'=>['required',Rule::in(['accept','decline','end','offer','answer','connected','restart','fail'])], 'sdp'=>'required_if:action,offer,answer|nullable|string|max:65536','generation'=>'sometimes|integer|min:0|max:3']);
        [$call,$peer,$changed]=DB::transaction(function() use($id,$u,$device,$v){
            $c=CrmCall::forUser($u->id)->whereKey($id)->lockForUpdate()->firstOrFail();
            $peer=$this->participants($c,$u);$action=$v['action'];$incoming=$c->callee_id===$u->id;
            if(!in_array($c->state,['ringing','accepted'],true))return [$c,$peer,false];
            if(!$peer){$c->finish('ended');return [$c,null,true];}
            if($c->expire())return [$c,$peer,true];
            $own=$this->owned($c,$u->id,$device);
            if($action==='accept'){
                abort_unless($incoming,403);
                if($c->state==='accepted'){abort_unless($own,409,'Call was answered on another device.');return [$c,$peer,false];}
                $c->forceFill(['state'=>'accepted','callee_device'=>$device,'callee_seen'=>now(),'accepted_at'=>now()])->save();
            }elseif($action==='decline'){
                abort_unless($incoming&&$c->state==='ringing',409,'Call is no longer ringing.');$c->finish('declined');
            }elseif($action==='end'){
                abort_unless($own,403);$c->finish('ended');
            }elseif(in_array($action,['connected','restart','fail'],true)){
                abort_unless($own&&$c->state==='accepted',403);
                // Stale retries cannot modify a more recent negotiation.
                if((int)($v['generation']??0)!==(int)$c->negotiation)return [$c,$peer,false];
                if($action==='fail'){$c->finish('failed');}
                elseif($action==='restart'){
                    abort_if($c->restart_count>=2,409,'Call reconnection limit reached.');
                    $c->forceFill(['negotiation'=>$c->negotiation+1,'restart_count'=>$c->restart_count+1,'offer'=>null,'answer'=>null,'caller_connected_at'=>null,'callee_connected_at'=>null])->save();
                }else{
                    abort_unless($c->offer&&$c->answer,409,'Call negotiation has not completed.');
                    $field=$incoming?'callee_connected_at':'caller_connected_at';
                    if(!$c->{$field})$c->forceFill([$field=>now()]);
                    if(!$c->connected_at&&$c->caller_connected_at&&$c->callee_connected_at)$c->connected_at=now();
                    $c->save();
                }
            }else{
                if((int)($v['generation']??0)!==(int)$c->negotiation)return [$c,$peer,false];
                abort_unless($own&&$c->state==='accepted'&&($action==='offer'?!$incoming:$incoming),403);
                abort_unless(str_starts_with($v['sdp'],'v=0')&&!str_contains($v['sdp'],"\0"),422,'Invalid session description.');
                if($action==='answer')abort_unless($c->offer,409,'Offer is not available yet.');
                // One negotiation per call. Repeated identical requests are safe after network retries.
                $old=$c->{$action};if($old!==null){abort_unless(hash_equals($old,$v['sdp']),409,'Call negotiation already submitted.');return [$c,$peer,false];}
                $c->forceFill([$action=>$v['sdp']])->save();
            }
            return [$c,$peer,true];
        },3);
        if($changed)$this->wake($call);
        return response()->json(['call'=>$peer?$this->data($call,$u,$device,$peer):null]);
    }
}
