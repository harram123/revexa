<?php
use Illuminate\Support\Facades\Artisan;use App\Models\User;use Illuminate\Support\Facades\Validator;
Artisan::command('crm:create-admin',function(){ $email=strtolower(trim($this->ask('Admin email')));$name=$this->ask('Admin name');$password=$this->secret('Password (minimum 12 characters)');Validator::make(compact('email','name','password'),['email'=>'required|email|unique:users','name'=>'required|max:150','password'=>'required|min:12|max:72'])->validate();User::create(['email'=>$email,'name'=>$name,'password'=>$password,'role'=>'admin','status'=>'active']);$this->info('Admin created.');});

Artisan::command('crm:doctor {--strict : Return failure if any readiness check warns}',function(){
    $checks=\App\Services\SystemHealth::checks();
    $this->table(['Check','Status','Details'],array_map(fn($c)=>[$c['name'],$c['status'],$c['detail']],$checks));
    $this->line('This checks configuration, not live delivery, load capacity, backups or external worker uptime.');
    return $this->option('strict') && collect($checks)->contains(fn($c)=>$c['status']!=='ok') ? 1 : 0;
})->purpose('Read-only CRM production configuration audit');

Artisan::command('crm:enable-word-search {--apply}',function(){
    if(\Illuminate\Support\Facades\DB::getDriverName()!=='mysql'){$this->error('Requires MySQL or MariaDB.');return 1;}
    if(\Illuminate\Support\Facades\Schema::hasIndex('messages','crm_message_fulltext')){$this->info('Index already exists.');return 0;}
    if(!$this->option('apply')){$this->warn('Preview only: would create FULLTEXT index on messages(body, attachment_name). It may lock a large table. Back up and schedule a maintenance window.');return 0;}
    \Illuminate\Support\Facades\Schema::table('messages',fn(\Illuminate\Database\Schema\Blueprint $t)=>$t->fullText(['body','attachment_name'],'crm_message_fulltext'));
    $this->info('Index created. Set CRM_WORD_SEARCH=true and refresh config cache.');return 0;
})->purpose('Opt-in MySQL/MariaDB word search index; no default production DDL');

// Start attendance before unrelated scheduled work. Laravel supports background
// command execution on Linux and Windows so reconciliation cannot serialize checkout.
// Keep existing mutex names/TTLs and verified-clock/job-state semantics unchanged.
$checkoutEvent=\Illuminate\Support\Facades\Schedule::command('crm:attendance-auto-checkout')->everyMinute()->withoutOverlapping(5)
    ->sendOutputTo(storage_path('logs/crm-attendance-auto-checkout-last.log'));
$reconcileEvent=\Illuminate\Support\Facades\Schedule::command('crm:attendance-reconcile')->everyFiveMinutes()->withoutOverlapping(10)
    ->sendOutputTo(storage_path('logs/crm-attendance-reconcile-last.log'));
$checkoutEvent->runInBackground();
$reconcileEvent->runInBackground();

Artisan::command('crm:upload-scanner-check',function(){
    $ready=\App\Services\UploadGuard::scannerReady();
    $this->line('Scanner mode: '.\App\Services\UploadGuard::scannerMode());
    if(!$ready){$this->error('No working local malware scanner. Configure CRM_CLAMD_SOCKET or CRM_CLAMSCAN_BINARY, or ask your hosting provider to enable ClamAV. Uploads remain protected.');return 1;}
    $this->info('Local malware scanner successfully scanned a clean test file.');return 0;
})->purpose('Check real upload scanning without accessing employee files');

// Retention is OFF until explicitly configured; never run an unbounded delete.
if(config('crm.activity_retention_days')>0 || config('crm.deleted_attachment_retention_days')>0){
    \Illuminate\Support\Facades\Schedule::command('crm:maintenance --apply --batch=500')->hourly()->withoutOverlapping(30);
}

Artisan::command('crm:rebuild-thread-index {--apply} {--batch=500}',function(){
    if(!$this->option('apply')){$this->line('Preview only. The command reads existing messages in ID batches and upserts derived conversation pointers. No messages are changed.');return 0;}
    $driver=\Illuminate\Support\Facades\DB::getDriverName();if(!in_array($driver,['mysql','sqlite'],true)){$this->error('Unsupported database.');return 1;}
    $batch=max(50,min(1000,(int)$this->option('batch')));$limit=\App\Models\Message::max('id')??0;$n=0;
    \App\Models\Message::where('id','<=',$limit)->select('id','sender_id','recipient_id')->chunkById($batch,function($messages)use(&$n){\Illuminate\Support\Facades\DB::transaction(fn()=>\App\Services\ThreadIndex::upsert($messages),3);$n+=$messages->count();if($n%10000===0)$this->line('Indexed '.$n.' messages');});
    $this->info('Processed '.$n.' messages. New chat sends also maintain the index. Set CRM_THREAD_INDEX=true only after successful completion.');return 0;
})->purpose('Backfill the optional derived conversation index without altering messages');

// Only call signaling is expired here; messages, files and users are never touched.
if(config('crm.calls_enabled',false))\Illuminate\Support\Facades\Schedule::call(function(){
    $cutoff=now()->subSeconds(75);
    \App\Models\CrmCall::open()->where(function($q) use($cutoff){
        $q->where(fn($b)=>$b->where('state','ringing')->where('ring_until','<=',now()))
          ->orWhere(fn($b)=>$b->where('state','accepted')->where(fn($x)=>$x->where('caller_seen','<',$cutoff)->orWhere('callee_seen','<',$cutoff)->orWhereNull('callee_seen')));
    })->select('id')->limit(500)->get()->each(function($row){
        \Illuminate\Support\Facades\DB::transaction(function() use($row){
            $c=\App\Models\CrmCall::open()->whereKey($row->id)->lockForUpdate()->first();if($c)$c->expire();
        },3);
    });
})->name('crm-call-expire')->everyMinute()->withoutOverlapping(5);


Artisan::command('crm:attendance-reconcile',function(){
    return \App\Services\AttendanceMaintenance::run('reconcile',$this);
})->purpose('Record missing scheduled shifts and approved leave using employee timezones');

Artisan::command('crm:attendance-auto-checkout',function(){
    return \App\Services\AttendanceMaintenance::run('auto_checkout',$this);
})->purpose('Close overdue open attendance safely, preserving legacy invalid records for review');

Artisan::command('crm:attendance-clock {timezone=America/New_York} {--diagnostic : Show OS wall-clock comparison only for troubleshooting}',function(){
    $zone=(string)$this->argument('timezone');
    try{$tz=new \DateTimeZone($zone);}catch(\Exception $e){$this->error('Invalid timezone. Use an IANA timezone, for example America/New_York.');return 1;}
    try{$now=\App\Services\WorkforceAttendance::now();}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){if($e->getStatusCode()!==503)throw $e;$this->error($e->getMessage());return 1;}
    $rows=[
        ['Verified internet source',\App\Services\WorkforceAttendance::clockSource()],
        ['Verified UTC',$now->format('Y-m-d H:i:s P')],
        ['Attendance clock Unix seconds',(string)$now->getTimestamp()],
        ['Employee timezone: '.$zone,$now->setTimezone($tz)->format('Y-m-d h:i:s A P (H:i:s)')],
        ['Application timezone',(string)config('app.timezone','UTC')],
    ];
    if($this->option('diagnostic')){
        $rows[]=['PHP system UTC (diagnostic only)',gmdate('Y-m-d H:i:s').' +00:00'];
        $rows[]=['OS difference (seconds; diagnostic only)',(string)(time()-$now->getTimestamp())];
    }
    $this->table(['Clock','Date and time'],$rows);
    $this->line('Attendance uses verified internet UTC converted to the assigned timezone. No database writes were made.');
    return 0;
})->purpose('Diagnose the server clock and employee timezone without changing attendance');

Artisan::command('crm:performance-indexes {--apply}',function(){
    $indexes=[
        ['crm_attendances',['status','work_date','id'],'crm_perf_att_status_date'],
        ['crm_attendances',['overtime_status','work_date','id'],'crm_perf_att_ot_date'],
        ['crm_attendances',['status','needs_review','shift_end','id'],'crm_perf_open_review'],
        ['crm_leave_requests',['status','start_date','id'],'crm_perf_leave_status_date'],
        ['users',['department','role','status','id'],'crm_perf_dept_role_status'],
        ['crm_mail_deliveries',['user_id','kind','created_at'],'crm_perf_mail_user_kind'],
        ['activity_logs',['action','created_at','id'],'crm_perf_log_action_date'],
        ['crm_leave_requests',['user_id','status','start_date','end_date'],'crm_perf_leave_user_range'],
        ['crm_attendances',['user_id','status','id'],'crm_perf_att_user_status'],
        ['crm_attendance_breaks',['attendance_id','ended_at','id'],'crm_perf_break_open'],
    ];
    foreach($indexes as [$table,$columns,$name]){
        if(\Illuminate\Support\Facades\Schema::hasIndex($table,$name)||\Illuminate\Support\Facades\Schema::hasIndex($table,$columns)){$this->line('Already present: '.$name);continue;}
        $this->line($table.' ('.implode(', ',$columns).') '.$name);
        if($this->option('apply'))\Illuminate\Support\Facades\Schema::table($table,fn(\Illuminate\Database\Schema\Blueprint $t)=>$t->index($columns,$name));
    }
    if(!$this->option('apply'))$this->warn('Preview only. Validate with EXPLAIN and back up; --apply may lock large tables.');
    return 0;
})->purpose('Preview or explicitly add non-destructive performance indexes');
