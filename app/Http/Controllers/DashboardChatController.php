<?php
namespace App\Http\Controllers;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Metadata-only analytics; never returns chat bodies, attachments or call signaling. */
final class DashboardChatController
{
    private const PAGE=20;
    private function actor(Request $r):User {
        $u=$r->user();abort_unless($u&&$u->status==='active'&&$u->allowsWorkspace('messenger.access'),403);return $u;
    }
    private function base(int $days) {
        $start=now()->startOfDay()->subDays($days-1);$end=$start->copy()->addDays($days);
        return DB::table('messages')->whereNull('deleted_at')->where('created_at','>=',$start)->where('created_at','<',$end);
    }
    private function person(User $u):array {
        return ['id'=>(int)$u->id,'name'=>$u->name,'role'=>$u->role,'status'=>$u->deleted_at?'deleted':$u->status,'profile_photo_url'=>$u->profile_photo_url];
    }
    public function users(Request $r) {
        $actor=$this->actor($r);abort_unless($actor->role==='admin',403);
        $v=$r->validate(['days'=>'nullable|in:7,30','q'=>'nullable|string|max:150','role'=>'nullable|in:admin,hr,employee','cursor'=>'nullable|string|max:1000']);$days=(int)($v['days']??7);
        $q=User::query()->select(['id','name','email','role','status','deleted_at','profile_photo_path']);
        if(!empty($v['role']))$q->where('role',$v['role']);
        if(!empty($v['q'])){$like='%'.str_replace(['!','%','_'],['!!','!%','!_'],$v['q']).'%';$q->where(fn($q)=>$q->whereRaw("name LIKE ? ESCAPE '!'",[$like])->orWhereRaw("email LIKE ? ESCAPE '!'",[$like]));}
        $page=$q->orderByDesc('id')->cursorPaginate(self::PAGE);$ids=$page->getCollection()->pluck('id');
        $sent=$this->base($days)->whereIn('sender_id',$ids)->groupBy('sender_id')->selectRaw('sender_id, COUNT(*) AS total')->pluck('total','sender_id');
        $received=$this->base($days)->whereIn('recipient_id',$ids)->groupBy('recipient_id')->selectRaw('recipient_id, COUNT(*) AS total')->pluck('total','recipient_id');
        $out=$page->toArray();$out['data']=$page->getCollection()->map(fn($u)=>$this->person($u)+['email'=>$u->email,'sent'=>(int)$sent->get($u->id,0),'received'=>(int)$received->get($u->id,0)])->all();
        return response()->json($out)->header('Cache-Control','private, no-store');
    }
    public function conversations(Request $r) {
        $actor=$this->actor($r);$v=$r->validate(['days'=>'nullable|in:7,30','user_id'=>'nullable|integer|min:1','after'=>'nullable|integer|min:0']);
        $id=(int)($v['user_id']??$actor->id);abort_unless($actor->role==='admin'||$id===(int)$actor->id,403);
        $target=User::findOrFail($id);$days=(int)($v['days']??7);$after=(int)($v['after']??0);
        // Independently limit both ordered directional aggregates. The first N
        // merged peers cannot be missing from either directional top N+1 list.
        $sent=$this->base($days)->where('sender_id',$id)->where('recipient_id','>',$after)->groupBy('recipient_id')->selectRaw('recipient_id AS peer_id, COUNT(*) AS total, MAX(created_at) AS last_at')->orderBy('recipient_id')->limit(self::PAGE+1)->get()->keyBy('peer_id');
        $received=$this->base($days)->where('recipient_id',$id)->where('sender_id','>',$after)->groupBy('sender_id')->selectRaw('sender_id AS peer_id, COUNT(*) AS total, MAX(created_at) AS last_at')->orderBy('sender_id')->limit(self::PAGE+1)->get()->keyBy('peer_id');
        $ids=$sent->keys()->concat($received->keys())->unique()->sort(SORT_NUMERIC)->values();$more=$ids->count()>self::PAGE;$ids=$ids->take(self::PAGE);
        $people=User::whereIn('id',$ids)->get(['id','name','role','status','deleted_at','profile_photo_path'])->keyBy('id');
        $data=$ids->map(function($peer)use($sent,$received,$people){
            $s=$sent->get($peer);$r=$received->get($peer);$person=$people->get($peer);$last=max($s?->last_at??'',$r?->last_at??'');
            return ['peer'=>$person?$this->person($person):['id'=>(int)$peer,'name'=>'Unavailable account','role'=>'unknown','status'=>'unknown','profile_photo_url'=>null],'sent'=>(int)($s?->total??0),'received'=>(int)($r?->total??0),'last_at'=>$last?\Illuminate\Support\Carbon::parse($last,config('app.timezone'))->toISOString():null];
        })->all();
        // Summary uses exactly the same period/deletion policy as the dashboard.
        $summary=['sent'=>$this->base($days)->where('sender_id',$id)->count(),'received'=>$this->base($days)->where('recipient_id',$id)->count()];
        return response()->json(['user'=>$this->person($target),'summary'=>$summary,'data'=>$data,'next_after'=>$more?(int)$ids->last():null,'days'=>$days])->header('Cache-Control','private, no-store');
    }
}
