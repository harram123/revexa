<?php
namespace App\Http\Controllers;
use App\Models\User;
use App\Services\WorkspacePermissions as Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class WorkspacePermissionController
{
    private function admin(Request $request): User
    {
        $actor=$request->user();abort_unless($actor&&$actor->role==='admin'&&$actor->status==='active',403);return $actor;
    }
    private function role(string $role): string { abort_unless($role==='hr',404);return $role; }
    private function target(User $person): User {abort_unless($person->role==='hr'&&!$person->deleted_at,404);return $person;}
    private function read(string $scope): array
    {
        $row=DB::table('crm_permission_profiles')->where('scope',$scope)->first();
        return ['settings'=>Permissions::decode($row?->settings),'revision'=>(int)($row?->revision??0)];
    }
    private function roleData(string $role): array
    {
        $data=$this->read('role:'.$role);
        return ['role'=>$role,'revision'=>$data['revision'],'settings'=>(object)$data['settings'],'global_settings'=>$this->read('global')['settings'],'effective'=>Permissions::resolve($role,$data['settings'],[],[],$this->read('global')['settings']),'editable'=>Permissions::editable($role)];
    }
    private function userData(User $person): array
    {
        $data=$this->read('user:'.$person->id);$role=$this->roleData($person->role);$scope=Permissions::departmentScope($person->role,$person->department);$department=$scope?$this->read($scope)['settings']:[];
        return ['user'=>['id'=>$person->id,'name'=>$person->name,'email'=>$person->email,'role'=>$person->role,'status'=>$person->status],
            'revision'=>$data['revision'],'role_revision'=>$role['revision'],'settings'=>(object)$data['settings'],'role_settings'=>$role['settings'],
            'department_settings'=>(object)$department,'global_settings'=>(object)$role['global_settings'],'effective'=>Permissions::resolve($person->role,(array)$role['settings'],$data['settings'],$department,(array)$role['global_settings']),'editable'=>$role['editable']];
    }
    public function index(Request $request)
    {
        $this->admin($request);$items=[];
        foreach(Permissions::ITEMS as $key=>$item)$items[]=['key'=>$key,'group'=>$item[0],'label'=>$item[1],'parent'=>$item[3]];
        return ['items'=>$items,'calls_enabled'=>(bool)config('crm.calls_enabled',false),'roles'=>['hr'=>$this->roleData('hr')]];
    }
    public function people(Request $request)
    {
        $this->admin($request);
        $v=$request->validate(['q'=>'nullable|string|max:150','role'=>'nullable|in:hr','cursor'=>'nullable|string|max:1000']);
        $q=User::query()->select(['id','name','email','role','status','profile_photo_path'])->whereNull('deleted_at')->where('role','hr');
        if(!empty($v['role']))$q->where('role',$v['role']);
        if(!empty($v['q'])){$like='%'.str_replace(['!','%','_'],['!!','!%','!_'],$v['q']).'%';$q->where(fn($q)=>$q->whereRaw("name LIKE ? ESCAPE '!'",[$like])->orWhereRaw("email LIKE ? ESCAPE '!'",[$like]));}
        return $q->orderByDesc('id')->cursorPaginate(25);
    }
    public function show(Request $request, User $person){$this->admin($request);return $this->userData($this->target($person));}
    private function validateSettings(Request $request,string $role): array
    {
        $v=$request->validate(['settings'=>'present|array','revision'=>'required|integer|min:0','role_revision'=>'sometimes|integer|min:0']);
        foreach($v['settings'] as $key=>$value) {
            if(!in_array($key,Permissions::editable($role),true)||!is_bool($value))throw ValidationException::withMessages(['settings'=>'Unknown, prohibited or non-boolean permission: '.$key]);
        }
        return $v;
    }
    private function write(User $admin,string $scope,array $v,?string $role=null): void
    {
        // Serialize permission writes using the two role rows (no user/session or message locks).
        // A role lock also protects an individual editor from saving against a stale role policy.
        DB::transaction(function()use($admin,$scope,$v,$role){
            $lock=$role?'role:'.$role:$scope;
            DB::table('crm_permission_profiles')->insertOrIgnore(['scope'=>$lock,'settings'=>'{}','revision'=>0]);
            $roleRow=DB::table('crm_permission_profiles')->where('scope',$lock)->lockForUpdate()->first();
            if($role)abort_unless(isset($v['role_revision'])&&(int)$roleRow->revision===(int)$v['role_revision'],409,'Role permissions changed. Reload before saving.');
            if($scope!==$lock)DB::table('crm_permission_profiles')->insertOrIgnore(['scope'=>$scope,'settings'=>'{}','revision'=>0]);
            $row=DB::table('crm_permission_profiles')->where('scope',$scope)->lockForUpdate()->first();
            abort_unless((int)$row->revision===(int)$v['revision'],409,'Permissions changed. Reload before saving.');
            DB::table('crm_permission_profiles')->where('scope',$scope)->update(['settings'=>json_encode((object)$v['settings'],JSON_THROW_ON_ERROR),'revision'=>(int)$row->revision+1,'updated_at'=>now()]);
            DB::table('activity_logs')->insert(['user_id'=>$admin->id,'action'=>'permissions.updated','details'=>json_encode(['scope'=>$scope,'before'=>Permissions::decode($row->settings),'after'=>$v['settings']]),'created_at'=>now(),'updated_at'=>now()]);
        },3);
    }
    public function saveRole(Request $request,string $role)
    {
        $admin=$this->admin($request);$role=$this->role($role);$v=$this->validateSettings($request,$role);
        $this->write($admin,'role:'.$role,$v);return $this->roleData($role);
    }
    public function saveUser(Request $request,User $person)
    {
        $admin=$this->admin($request);$person=$this->target($person);$v=$this->validateSettings($request,$person->role);
        $this->write($admin,'user:'.$person->id,$v,$person->role);return $this->userData($person);
    }
}
