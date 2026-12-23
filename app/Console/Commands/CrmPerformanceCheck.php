<?php
namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class CrmPerformanceCheck extends Command
{
    protected $signature='crm:performance-check';
    protected $description='Inspect performance configuration and bounded operational backlogs (read-only)';
    public function handle():int
    {
        $this->table(['Component','Current setting'],[
            ['Cache',config('cache.default')],['Session driver',config('session.driver')],['Queue',config('queue.default')],
            ['Account mail queue',config('crm.mail_queue')?'enabled':'disabled'],['Clock relay',config('crm.clock_relay_port')?'configured':'disabled'],
            ['History cache seconds',max(30,min(300,(int)config('crm.dashboard_history_seconds',120)))],
            ['Slow request sampling (%)',config('crm.performance_sample_percent',10)],['OPcache extension (CLI)',extension_loaded('Zend OPcache')?'available':'unavailable'],
            ['Projected workforce rows',config('crm.workforce_projected_reads')?'enabled':'disabled'],
        ]);
        $this->line('Web-server OPcache, Redis and worker throughput must be checked on the actual host.');
        try{
            $this->line('Pending old account email (up to 101): '.DB::table('crm_mail_deliveries')->where('status','pending')->where('created_at','<',now()->subMinutes(5))->limit(101)->pluck('id')->count());
            $this->line('Failed jobs (up to 101): '.DB::table('failed_jobs')->limit(101)->pluck('id')->count());
            if(config('session.driver')==='database')$this->line('Expired sessions (up to 501): '.DB::connection(config('session.connection'))->table(config('session.table','sessions'))->where('last_activity','<',time()-max(1,(int)config('session.lifetime',120))*60)->limit(501)->pluck('id')->count());
        }catch(\Throwable $e){$this->warn('Backlog check failed; check database schema and connectivity.');return 1;}
        $size=0;foreach(glob(storage_path('logs/*.log'))?:[] as $file){if(!is_link($file)&&is_file($file))$size+=(int)filesize($file);}
        $this->line('Log files total MiB: '.round($size/1048576,2));
        $this->line('Use crm:doctor, crm:release-check and crm:maintenance (preview) for other checks. No records were changed.');
        return 0;
    }
}
