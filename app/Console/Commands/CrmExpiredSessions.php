<?php
namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class CrmExpiredSessions extends Command
{
    protected $signature='crm:expired-sessions {--apply : Delete only sessions older than the configured lifetime plus a 1-day safety margin} {--batch=500}';
    protected $description='Preview or prune a bounded batch of expired database sessions; never touch active sessions';
    public function handle():int
    {
        if(config('session.driver')!=='database'){$this->warn('Not using database sessions; no action taken.');return 0;}
        $table=DB::connection(config('session.connection'))->table(config('session.table','sessions'));
        $cutoff=time()-max(1,(int)config('session.lifetime',120))*60-86400;
        $ids=(clone $table)->where('last_activity','<',$cutoff)->orderBy('last_activity')->limit(max(1,min(1000,(int)$this->option('batch'))))->pluck('id');
        $count=$this->option('apply')?(clone $table)->whereIn('id',$ids)->where('last_activity','<',$cutoff)->delete():$ids->count();
        $this->info(($this->option('apply')?'Expired sessions removed: ':'Preview eligible sessions: ').$count.'. Active sessions and attendance are unchanged.');return 0;
    }
}
