<?php
namespace App\Services;
use App\Models\User;
final class DepartmentAccess {
    public static function restrict($query,User $actor,string $column='department') {
        if($actor->role==='hr'&&config('crm.hr_department_scope',false)){
            if(!strlen(trim((string)$actor->department)))$query->whereRaw('1=0');else $query->where($column,$actor->department);
        }
        return $query;
    }
    public static function check(User $actor,User $target):void {
        if($actor->role==='hr'&&config('crm.hr_department_scope',false))abort_unless(strlen(trim((string)$actor->department))&&$actor->department===$target->department,403,'Employee belongs to another department.');
    }
}
