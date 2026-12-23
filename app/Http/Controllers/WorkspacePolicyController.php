<?php
namespace App\Http\Controllers;
use App\Models\User;
use App\Services\{WorkspacePermissions as P,CommunicationPolicy as C};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class WorkspacePolicyController
{
    private function admin(Request $r):User { $u=$r->user();abort_unless($u&&$u->role==='admin'&&$u->status==='active',403);return $u; }
    private function read(string $scope):array {$row=DB::table('crm_permission_profiles')->where('scope',$scope)->first();return ['settings'=>(object)P::decode($row?->settings),'revision'=>(int)($row?->revision??0)];}
    public function index(Request $r){$this->admin($r);$comm=$this->read('communication');$comm['settings']=array_replace(C::DEFAULTS,(array)$comm['settings']);return ['communication'=>$comm,'strict_employee_chat'=>(bool)config('crm.strict_employee_chat',true),'global'=>$this->read('global'),'items'=>P::ITEMS];}
    private function settings(Request $r,array $keys,bool $denyOnly=false):array {
        $v=$r->validate(['settings'=>'present|array','revision'=>'required|integer|min:0']);
        foreach($v['settings'] as $k=>$value)if(!in_array($k,$keys,true)||!is_bool($value)||($denyOnly&&$value!==false))throw ValidationException::withMessages(['settings'=>'Invalid permission or value.']);return $v;
    }
    private function write(User $u,string $scope,array $v,string $action='permissions.policy_updated'):array {
        DB::transaction(function()use($u,$scope,$v,$action){
            DB::table('crm_permission_profiles')->insertOrIgnore(['scope'=>$scope,'settings'=>'{}','revision'=>0]);
            $row=DB::table('crm_permission_profiles')->where('scope',$scope)->lockForUpdate()->first();
            abort_unless((int)$row->revision===(int)$v['revision'],409,'Settings changed. Reload and try again.');
            DB::table('crm_permission_profiles')->where('scope',$scope)->update(['settings'=>json_encode((object)$v['settings'],JSON_THROW_ON_ERROR),'revision'=>$row->revision+1,'updated_at'=>now()]);
            DB::table('activity_logs')->insert(['user_id'=>$u->id,'action'=>$action,'details'=>json_encode(['scope'=>$scope,'before'=>P::decode($row->settings),'after'=>$v['settings']]),'created_at'=>now(),'updated_at'=>now()]);
        },3);return $this->read($scope);
    }
    public function save(Request $r,string $scope){$u=$this->admin($r);abort_unless($scope==='communication',404);$v=$this->settings($r,$scope==='communication'?array_keys(C::DEFAULTS):array_keys(P::ITEMS),$scope==='global');$out=$this->write($u,$scope,$v);if($scope==='communication')$out['settings']=array_replace(C::DEFAULTS,(array)$out['settings']);return $out;}
    private function department(Request $r):array {$v=$r->validate(['role'=>'required|in:hr','department'=>'required|string|max:150']);return [$v['role'],P::departmentScope($v['role'],$v['department'])];}
    public function departmentRead(Request $r){$this->admin($r);[$role,$scope]=$this->department($r);return $this->read($scope)+['editable'=>P::editable($role)];}
    public function departmentSave(Request $r){$u=$this->admin($r);[$role,$scope]=$this->department($r);return $this->write($u,$scope,$this->settings($r,P::editable($role)))+['editable'=>P::editable($role)];}
    public function audit(Request $r){$this->admin($r);$v=$r->validate(['before'=>'nullable|integer|min:1']);$rows=DB::table('activity_logs')->whereIn('action',['permissions.updated','permissions.policy_updated','permissions.bulk_updated'])->when(isset($v['before']),fn($q)=>$q->where('id','<',$v['before']))->orderByDesc('id')->limit(31)->get(['id','action','details','created_at']);$more=$rows->count()>30;$rows=$rows->take(30)->values();return ['data'=>$rows->map(fn($x)=>['id'=>$x->id,'action'=>$x->action,'details'=>json_decode($x->details,true),'created_at'=>$x->created_at]),'next_before'=>$more?$rows->last()->id:null];}
    public function bulk(Request $r){
        $u=$this->admin($r);$v=$r->validate(['users'=>'required|array|min:1|max:25','users.*.id'=>'required|integer|distinct','users.*.revision'=>'required|integer|min:0','role'=>'required|in:hr','settings'=>'present|array']);
        foreach($v['settings'] as $k=>$value)if(!in_array($k,P::editable($v['role']),true)||!is_bool($value))throw ValidationException::withMessages(['settings'=>'Invalid role permission.']);
        $targets=collect($v['users'])->sortBy('id');DB::transaction(function()use($u,$v,$targets){
            foreach($targets as $target){$person=User::whereKey($target['id'])->whereNull('deleted_at')->where('role',$v['role'])->first();abort_unless($person,422,'Every selected account must match the chosen role.');$scope='user:'.$person->id;$this->write($u,$scope,['revision'=>$target['revision'],'settings'=>$v['settings']],'permissions.bulk_updated');}
        },3);return ['updated'=>$targets->count()];
    }
}
