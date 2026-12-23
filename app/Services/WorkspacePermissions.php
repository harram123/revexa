<?php
namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Role ceilings cannot be raised by editable settings. Resolve once per user per request. */
final class WorkspacePermissions
{
    public const ITEMS = [
        'people.view'=>['People','View people','hr',null],
        'people.invite'=>['People','Invite employees','hr','people.view'],
        'people.edit'=>['People','Edit employee details','hr','people.view'],
        'people.status'=>['People','Activate / deactivate employees','hr','people.view'],
        'people.resend'=>['People','Renew password setup links','hr','people.view'],
        'people.revoke'=>['People','Sign out employee devices','hr','people.view'],
        'attendance.view'=>['Attendance','View workforce attendance','hr',null],
        'attendance.correct'=>['Attendance','Correct attendance with audit history','hr','attendance.view'],
        'attendance.export'=>['Attendance','Export attendance reports','hr','attendance.view'],
        'shift.view'=>['Attendance','View shift schedules','hr',null],
        'shift.assign'=>['Attendance','Assign shift schedules','hr','shift.view'],
        'leave.view'=>['Attendance','View leave requests','hr',null],
        'leave.approve'=>['Attendance','Review or cancel leave','hr','leave.view'],
        'overtime.view'=>['Attendance','View overtime','hr',null],
        'overtime.approve'=>['Attendance','Approve or reject overtime','hr','overtime.view'],
        'messenger.access'=>['Messenger','Open Messenger and read chats','both',null],
        'chat.send'=>['Messenger','Send and reply to messages','both','messenger.access'],
        'chat.upload'=>['Messenger','Share attachments','both','chat.send'],
        'chat.download'=>['Messenger','Preview / download files and shared media','both','messenger.access'],
        'chat.search'=>['Messenger','Search chat history','both','messenger.access'],
        'chat.edit'=>['Messenger','Edit own messages','both','messenger.access'],
        'chat.delete'=>['Messenger','Delete own messages for everyone','both','messenger.access'],
        'chat.react'=>['Messenger','React to messages','both','messenger.access'],
        'calls.voice'=>['Calls','Make and receive voice calls','both','messenger.access'],
        'calls.video'=>['Calls','Make and receive video calls','both','messenger.access'],
        'calls.history'=>['Calls','View own call history','both','messenger.access'],
        'profile.edit'=>['Profile','Edit own name and phone','both',null],
        'profile.photo'=>['Profile','Upload / remove own photo','both',null],
    ];

    public static function defaults(string $role): array
    {
        $out=[];
        foreach(self::ITEMS as $key=>$item) $out[$key]=$role==='admin'||($role==='hr')||($role==='employee'&&$item[2]==='both');
        return $out;
    }
    public static function editable(string $role): array
    {
        return array_keys(array_filter(self::defaults($role)));
    }
    public static function decode(?string $value): array
    {
        $decoded=json_decode($value??'{}',true);
        return is_array($decoded)?array_filter($decoded,fn($v)=>is_bool($v)):[];
    }
    public static function resolve(string $role,array $roleSettings=[],array $overrides=[],array $department=[],array $global=[]): array
    {
        $base=self::defaults($role);
        if($role==='admin')return $base;
        foreach($base as $key=>$allowed){
            if(!$allowed)continue;
            $base[$key]=(bool)($overrides[$key]??$department[$key]??$roleSettings[$key]??true);
        }
        $legacy=['attendance.view'=>'people.view','attendance.correct'=>'people.edit','attendance.export'=>'people.view','shift.view'=>'people.view','shift.assign'=>'people.edit','leave.view'=>'people.view','leave.approve'=>'people.edit','overtime.view'=>'people.view','overtime.approve'=>'people.edit'];
        foreach($legacy as $key=>$old)if($role==='hr'&&!array_key_exists($key,$overrides)&&!array_key_exists($key,$department)&&!array_key_exists($key,$roleSettings))$base[$key]=$base[$old]&&($global[$old]??true)&&($global['people.view']??true)&&$base['people.view'];
        foreach($global as $key=>$value)if($value===false&&array_key_exists($key,$base))$base[$key]=false;
        // Parents precede their children in ITEMS. Disabling a parent disables every dependent action.
        foreach(self::ITEMS as $key=>$item)if($item[3]!==null&&!$base[$item[3]])$base[$key]=false;
        return $base;
    }
    public static function departmentScope(string $role,?string $department):?string {
        $name=trim((string)$department);return $name===''?null:'dept:'.$role.':'.substr(hash('sha256',mb_strtolower($name,'UTF-8')),0,40);
    }
    /** Re-authorize mutating staff actions under an actor row lock, before locking the target. */
    public static function lockedStaff(User $actor,string $permission):User {
        $fresh=User::lockForUpdate()->findOrFail($actor->id);
        abort_unless($fresh->status==='active'&&!$fresh->deleted_at&&in_array($fresh->role,['admin','hr'],true),403,'Staff access changed.');
        if(app()->bound('request'))request()->attributes->remove('crm.permissions.'.$fresh->id.'.'.$fresh->role);
        abort_unless($fresh->allowsWorkspace($permission),403,'Staff permission changed.');
        return $fresh;
    }
    private static function runtime(array $permissions):array {
        if(!config('crm.calls_enabled',false))foreach(['calls.voice','calls.video','calls.history'] as $key)$permissions[$key]=false;
        return $permissions;
    }
    public static function forUser(User $user): array
    {
        if($user->role==='admin')return self::runtime(self::defaults('admin'));
        $cacheKey='crm.permissions.'.$user->id.'.'.$user->role;
        $request=app()->bound('request')?request():null;
        if($request&&$request->attributes->has($cacheKey))return $request->attributes->get($cacheKey);
        $role='role:'.$user->role;$person='user:'.$user->id;
        $department=self::departmentScope($user->role,$user->department);
        $rows=DB::table('crm_permission_profiles')->whereIn('scope',array_filter([$role,$person,$department,'global']))->pluck('settings','scope');
        $effective=self::resolve($user->role,self::decode($rows->get($role)),self::decode($rows->get($person)),self::decode($department?$rows->get($department):null),self::decode($rows->get('global')));
        $effective=self::runtime($effective);
        if($request)$request->attributes->set($cacheKey,$effective);
        return $effective;
    }
}
