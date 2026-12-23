<?php
namespace App\Http\Controllers;

use App\Models\{User,Message,CrmCall};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class DashboardController
{
    public function index(Request $request)
    {
        $user=$request->user();abort_unless($user&&$user->status==='active',403);
        $request->validate(['days'=>'nullable|in:7,30,all']);
        $period=$request->input('days')??7;
        $days=$period==='all'?'all':(int)$period;
        $permissions=$user->workspacePermissions();$staff=$user->role==='admin'||($user->role==='hr'&&$permissions['people.view']);
        $all=$user->role==='admin';$chat=$permissions['messenger.access'];$calls=$permissions['calls.history'];
        $key='crm:dashboard:v62:'.($all?'company':$user->id).':'.$days.':'.hash('sha256',json_encode([$user->role,$staff,$chat,$calls,config('crm.hr_department_scope'),$user->department]));
        $manual=$request->header('X-CRM-Refresh')==='1';
        $snapshot=\App\Services\AnalyticsSnapshot::get($key,30,$manual,function()use($user,$days,$staff,$all,$chat,$calls,$key,$manual){
            $end=now()->startOfDay()->addDay();
            $start=$days==='all'?null:now()->startOfDay()->subDays($days-1);
            $range=fn($q)=>$q->when($start,fn($q)=>$q->where('created_at','>=',$start))->where('created_at','<',$end);
            $dates=[];if($start)for($i=0;$i<$days;$i++)$dates[$start->copy()->addDays($i)->toDateString()]=0;
            // All-time graphs use calendar months; long histories are grouped by year.
            // Aggregate in SQL rather than loading individual messages or dates into PHP.
            $series=function($q)use($dates,$range,$days){
                $bucket=$days==='all'?'SUBSTR(created_at,1,7)':'DATE(created_at)';
                $rows=$range($q)->selectRaw($bucket.' AS day, COUNT(*) AS total')->groupByRaw($bucket)->orderBy('day')->pluck('total','day')->all();
                if($days==='all'&&count($rows)>36){$years=[];foreach($rows as $month=>$total){$year=substr((string)$month,0,4);$years[$year]=($years[$year]??0)+(int)$total;}$rows=$years;}
                return array_map('intval',array_replace($dates,$rows));
            };
            $out=['days'=>$days,'scope'=>$all?'company':'personal','generated_at'=>now()->toISOString(),'timezone'=>config('app.timezone'),'people'=>null,'roles'=>null,'online'=>null,'messages'=>null,'calls'=>null,'invites'=>null,'activity'=>[]];
            if($staff){
                $people=User::query()->whereNull('deleted_at')->whereIn('role',['hr','employee'])->when(!$all,fn($q)=>$q->where('role','employee'));
                \App\Services\DepartmentAccess::restrict($people,$user);
                $out['people']=array_map('intval',(clone $people)->selectRaw('status,COUNT(*) AS total')->groupBy('status')->pluck('total','status')->all());
                $out['roles']=array_map('intval',(clone $people)->selectRaw('role,COUNT(*) AS total')->groupBy('role')->pluck('total','role')->all());
                $out['online']=(clone $people)->where('role','employee')->where('status','active')->where('last_seen_at','>',now()->subSeconds(90))->count();
            }
            // Historical aggregation is separately bounded and shared for identical authorized scopes.
            $history=\App\Services\AnalyticsSnapshot::get($key.':history:'.now()->toDateString(),$days==='all'?max(30,min(300,(int)config('crm.dashboard_history_seconds',120))):30,$manual,function()use($user,$staff,$all,$chat,$calls,$series,$range){
                $out=['messages'=>null,'calls'=>null,'invites'=>null,'activity'=>[],'analytics_generated_at'=>now()->toISOString()];
                if($staff){
                $employeeScope=\App\Services\DepartmentAccess::restrict(User::where('role','employee'),$user);
                $mail=DB::table('crm_mail_deliveries')->where('kind','invite')->when(!$all,fn($q)=>$q->whereIn('user_id',(clone $employeeScope)->select('id')));
                $activation=DB::table('activity_logs')->where('action','activated')->when(!$all,fn($q)=>$q->whereIn('user_id',(clone $employeeScope)->select('id')));
                $out['invites']=['daily'=>$series(clone $mail),'activations'=>$series($activation),'status'=>array_map('intval',$range(clone $mail)->selectRaw('status,COUNT(*) AS total')->groupBy('status')->pluck('total','status')->all())];
            }
            if($chat){$q=Message::query()->whereNull('deleted_at')->when(!$all,fn($q)=>$q->where(fn($b)=>$b->where('sender_id',$user->id)->orWhere('recipient_id',$user->id)));$daily=$series(clone $q);$out['messages']=['daily'=>$daily,'period_total'=>array_sum($daily)];}
            if($calls){$q=CrmCall::query()->when(!$all,fn($q)=>$q->forUser($user->id));$daily=$series(clone $q);$q=$range($q);$out['calls']=['daily'=>$daily,'period_total'=>array_sum($daily),'kinds'=>array_map('intval',(clone $q)->selectRaw('kind,COUNT(*) AS total')->groupBy('kind')->pluck('total','kind')->all()),'states'=>array_map('intval',(clone $q)->selectRaw('state,COUNT(*) AS total')->groupBy('state')->pluck('total','state')->all())];}
            // Recent activity deliberately contains metadata only, never message bodies or SDP.
            if($all){$out['activity']=DB::table('activity_logs')->whereIn('action',['login','user.invited','user.status_changed','user.archived','user.restored','permissions.updated','permissions.policy_updated','permissions.bulk_updated','activated'])->orderByDesc('id')->limit(6)->get(['action','created_at'])->map(fn($row)=>['action'=>$row->action,'created_at'=>\Illuminate\Support\Carbon::parse($row->created_at,config('app.timezone'))->toISOString()])->all();}
                return $out;
            });
            $out=array_replace($out,$history);
            return $out;
        });
        // Operational health is not historical analytics. Never reuse a cached warning.
        unset($snapshot['attendance_health']);
        if($all)$snapshot['attendance_health']=\App\Services\AttendanceJobMonitor::summary();
        // Existing dashboard and workspace polling provide recovery even without cron.
        \App\Services\AttendanceMaintenance::afterResponse();
        return response()->json($snapshot)->header('Cache-Control','private, no-store');
    }
}
