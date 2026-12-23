<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;

final class CommunicationPolicy
{
    public const DEFAULTS=['admin:admin'=>true,'admin:hr'=>true,'admin:employee'=>true,'hr:hr'=>true,'hr:employee'=>true,'employee:employee'=>false];
    public static function key(string $a,string $b):?string {
        if(!in_array($a,['admin','hr','employee'],true)||!in_array($b,['admin','hr','employee'],true))return null;
        $order=['admin'=>0,'hr'=>1,'employee'=>2];return $order[$a]<=$order[$b]?"$a:$b":"$b:$a";
    }
    public static function settings():array {
        $request=app()->bound('request')?request():null;$key='crm.communication.policy';
        if($request&&$request->attributes->has($key))return $request->attributes->get($key);
        $value=array_replace(self::DEFAULTS,array_intersect_key(WorkspacePermissions::decode(DB::table('crm_permission_profiles')->where('scope','communication')->value('settings')),self::DEFAULTS));
        if(config('crm.strict_employee_chat',true))foreach(['admin:admin','admin:hr','hr:hr','employee:employee'] as $blocked)$value[$blocked]=false;
        if($request)$request->attributes->set($key,$value);return $value;
    }
    public static function allows(string $a,string $b):bool {return self::settings()[self::key($a,$b)??'']??false;}
    public static function peers(string $role):array {return array_values(array_filter(['admin','hr','employee'],fn($other)=>self::allows($role,$other)));}
}
