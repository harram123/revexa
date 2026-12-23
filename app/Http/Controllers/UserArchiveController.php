<?php
namespace App\Http\Controllers;
use App\Models\User;
use App\Services\SessionSecurity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Password};

final class UserArchiveController
{
    private function admin(Request $r): User {
        $actor=$r->user();abort_unless($actor&&$actor->role==='admin'&&$actor->status==='active',403);return $actor;
    }
    private function archive(Request $r,array $ids):array {
        $actor=$this->admin($r);$ids=array_values(array_unique(array_map('intval',$ids)));sort($ids);
        $count=DB::transaction(function()use($actor,$ids){
            $people=User::whereIn('id',$ids)->orderBy('id')->lockForUpdate()->get();
            abort_unless($people->count()===count($ids),404,'One or more accounts no longer exist. No accounts were deleted.');
            // Validate the entire batch before making any change.
            foreach($people as $p)abort_unless(in_array($p->role,['hr','employee'],true)&&$p->id!==$actor->id,403,'Admin accounts cannot be deleted.');
            $changed=0;
            foreach($people as $p){
                if($p->deleted_at)continue;
                $old=$p->status;
                if($old==='active')\App\Services\WorkforceAttendance::closeForAccount($p,$actor->id);
                $p->forceFill(['deleted_at'=>now(),'status'=>'inactive','last_seen_at'=>null])->save();
                DB::table('invitations')->where('user_id',$p->id)->delete();
                Password::broker()->deleteToken($p);SessionSecurity::revoke($p);
                DB::table('activity_logs')->insert(['user_id'=>$actor->id,'action'=>'user.archived','details'=>json_encode(['target'=>$p->id,'from'=>$old]),'created_at'=>now(),'updated_at'=>now()]);
                $changed++;
            }
            return $changed;
        },3);
        cache()->forget('crm:staff:stats:v1');return ['deleted'=>$count,'requested'=>count($ids)];
    }
    public function destroy(Request $r,User $p):array {return $this->archive($r,[$p->id]);}
    public function bulk(Request $r):array {
        $this->admin($r);$v=$r->validate(['ids'=>'required|array|min:1|max:25','ids.*'=>'required|integer|min:1|distinct']);return $this->archive($r,$v['ids']);
    }
    public function restore(Request $r,User $p):array {
        $actor=$this->admin($r);
        $p=DB::transaction(function()use($actor,$p){
            $p=User::lockForUpdate()->findOrFail($p->id);
            abort_unless(in_array($p->role,['hr','employee'],true),403);abort_unless($p->deleted_at,409,'This account is not deleted.');
            // Never reactivate a removed account implicitly. Unactivated accounts
            // return to pending invitation, and need a newly generated setup link.
            $p->forceFill(['deleted_at'=>null,'status'=>$p->password?'inactive':'invited','last_seen_at'=>null])->save();
            DB::table('activity_logs')->insert(['user_id'=>$actor->id,'action'=>'user.restored','details'=>json_encode(['target'=>$p->id,'status'=>$p->status]),'created_at'=>now(),'updated_at'=>now()]);return $p;
        },3);
        cache()->forget('crm:staff:stats:v1');return ['user'=>$p];
    }
}
