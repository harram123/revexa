<?php
namespace App\Services;

use Illuminate\Support\Facades\{DB,Schema,Storage};

class SystemHealth
{
    public static function checks(): array
    {
        $checks=[];
        $add=function($name,$ok,$detail)use(&$checks){$checks[]=['name'=>$name,'status'=>$ok?'ok':'warning','detail'=>$detail];};
        try{DB::select('SELECT 1');$add('Database',true,'Connection available.');}catch(\Throwable $e){$add('Database',false,'Connection failed.');}
        $add('Application mode',app()->environment('production')&&!config('app.debug'),'Production deployment requires APP_ENV=production and APP_DEBUG=false.');
        $add('Application key',!empty(config('app.key')),'An existing APP_KEY must be preserved.');
        $manifest=public_path('build/manifest.json');$built=false;
        if(is_file($manifest)){$m=json_decode((string)file_get_contents($manifest),true);$built=is_array($m)&&isset($m['resources/js/main.jsx']['file']);if($built)foreach($m as $entry){foreach(array_merge(isset($entry['file'])?[$entry['file']]:[],$entry['css']??[],$entry['assets']??[]) as $file)if(!is_file(public_path('build/'.$file)))$built=false;}}
        $add('Frontend assets',$built,'Build locally with npm run build; deploy the complete public/build directory.');
        $add('Development hot file',!is_file(public_path('hot')),'Remove public/hot before production deployment. Production ignores it.');
        $add('HTTPS and cookie',str_starts_with((string)config('app.url'),'https://') && config('session.secure')===true,'Use HTTPS and SESSION_SECURE_COOKIE=true in production.');
        $add('Session storage',config('session.driver')==='database','Database sessions enable device list; other drivers still use revocation versions.');
        $mail=!in_array(config('mail.default'),['log','array',null],true);$add('Email transport',$mail,$mail?'Configured transport; delivery is not verified by this check.':'Real delivery disabled until SMTP or another transport is configured.');
        $async=config('crm.mail_queue')&&config('queue.default')!=='sync';$add('Email queue',$async,$async?'Configured; an external worker must be supervised.':'Synchronous fallback; enable a worker before opting in.');
        try{$pending=DB::table('crm_mail_deliveries')->where('status','pending')->where('created_at','<',now()->subMinutes(5))->limit(101)->pluck('id')->count();$add('Email backlog',$pending===0,$pending?'Pending email older than five minutes; inspect worker.':'No old pending delivery records (not a worker heartbeat).');}catch(\Throwable $e){$add('Mail records',false,'Run pending migrations.');}
        $relay=AttendanceClockRelay::configured();
        if($relay){try{$sample=AttendanceClockRelay::read();$add('Local verified clock relay',!str_contains($sample['source'],'holdover'),'Loopback relay answered with a verified sample. Supervise crm:clock-serve.');}catch(\Throwable $e){$add('Local verified clock relay',false,'Optional relay unavailable; attendance uses direct verified HTTPS (if reachable). Start crm:clock-serve only for acceleration.');}}
        else $add('Local verified clock relay',true,'Not configured. Direct verified HTTPS is active; optional relay can reduce latency.');
        try{$add('Attendance action receipts',Schema::hasTable('crm_attendance_action_receipts'),'Run the additive migration before deploying the new frontend.');}catch(\Throwable $e){$add('Attendance action receipts',false,'Database unavailable.');}
        $add('Performance logging',(int)config('crm.performance_sample_percent',10)>0,'Sampled slow API/SQL metrics in storage/logs/crm-performance-*.log; 14-day rotation. No SQL or PII.');
        $add('Redis cache',config('cache.default')==='redis','Database/other cache remains supported. Redis is recommended for high concurrency.');
        $live=config('broadcasting.default')==='reverb';$host=(string)config('broadcasting.connections.reverb.options.host');$secure=config('broadcasting.connections.reverb.options.scheme')==='https';
        $add('Realtime transport',$live&&$host!==''&&!in_array($host,['localhost','127.0.0.1','0.0.0.0'],true)&&$secure,'Production Reverb needs a reachable WSS reverse proxy; polling remains available.');
        $scannerRequired=UploadGuard::required();
        $scannerReady=$scannerRequired&&UploadGuard::scannerReady();
        $fallback=(!config('crm.clamd_socket')&&!config('crm.clamscan_binary')&&config('crm.chat_image_fallback',true)&&ChatRasterNormalizer::available());
        $add('Malware scanning',$scannerReady,$scannerReady?'Local scanner clean-file probe succeeded; every upload is still scanned individually.':($scannerRequired?($fallback?'No working scanner. Only rebuilt JPG/PNG/WebP chat images may be accepted when no scanner backend is found; documents and other files remain blocked. This is not antivirus.':'Required/configured scanner is unavailable; uploads remain blocked.'):'Scanning disabled; configure local ClamAV before enabling in production.'));
        $add('TURN relay',!config('crm.calls_enabled')||(!empty(config('crm_calls.turn'))&&!empty(config('crm_calls.turn_secret'))),config('crm.calls_enabled')?'Configure a reachable TURN relay; connection not tested.':'Calls disabled by workspace policy.');
        // Use the live verified UTC sample for attendance health, not the host wall clock.
        $verifiedNow=null;$source='unavailable';
        try{$verifiedNow=WorkforceAttendance::now()->getTimestamp();$source=WorkforceAttendance::clockSource();}catch(\Throwable $e){}
        try{$add('Attendance scheduler state',Schema::hasTable('crm_attendance_job_states')&&Schema::hasColumn('crm_attendance_job_states','recovery_cursor')&&Schema::hasColumn('crm_attendance_job_states','recovery_failures'),'Durable verified UTC job state and bounded recovery checkpoints. Run the additive migration if missing.');}catch(\Throwable $e){$add('Attendance scheduler state',false,'Database unavailable.');}
        foreach(AttendanceJobMonitor::health($verifiedNow) as $job=>$result){
            $status=$result['status'];$ok=in_array($status,['ok','running'],true);
            $last=$result['last_success_at'];
            $detail=$last===null?'No verified successful run recorded.':'Last verified success: '.gmdate('Y-m-d H:i:s',$last).' UTC.';
            if($result['age_seconds']!==null)$detail.=' Age: '.$result['age_seconds'].' seconds.';
            $add('Attendance '.$job.'_heartbeat',$ok,'Latest run: '.$status.'; failed: '.$result['failed'].'. '.$detail.' Automatic recovery during authenticated workspace use; cron required for unattended execution.');
        }
        $add('Verified attendance clock',$verifiedNow!==null&&!str_contains($source,'holdover'),'Current verified clock: '.$source.'. Attendance never uses OS wall time. Short holdover is degraded.');
        try{$count=DB::table('crm_attendances')->where('needs_review',true)->count();$add('Attendance review queue',$count===0,$count.' flagged records require staff review.');}catch(\Throwable $e){$add('Attendance migration',false,'Run pending migrations.');}
        $add('Image optimizer',extension_loaded('gd')&&config('crm.image_optimization'),'GD optional; validated originals are retained if optimization is unavailable.');
        $add('Log retention',(int)config('crm.activity_retention_days')>0,'Disabled by default. Enable only after retention policy and backup approval.');
        $add('Attachment retention',(int)config('crm.deleted_attachment_retention_days')>0,'Disabled by default. Only already-deleted messages are eligible.');
        $add('Conversation index',config('crm.thread_index'),'Enable only after crm:rebuild-thread-index --apply has completed. Default queries remain authoritative.');
        try{$word=config('crm.word_search')&&DB::getDriverName()==='mysql'&&Schema::hasIndex('messages','crm_message_fulltext');}catch(\Throwable $e){$word=false;}
        $add('Indexed word search',$word,'Optional MySQL/MariaDB full-text index; literal search works without it.');
        return $checks;
    }
}
