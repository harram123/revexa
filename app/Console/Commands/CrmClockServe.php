<?php
namespace App\Console\Commands;

use App\Services\{AttendanceClockRelay,InternetAttendanceClock};
use Illuminate\Console\Command;

final class CrmClockServe extends Command
{
    protected $signature='crm:clock-serve';
    protected $description='Serve one verified monotonic clock on loopback (optional, supervise this process)';
    public function handle():int
    {
        try{[$port,$key]=AttendanceClockRelay::credentials();}catch(\RuntimeException $e){$this->error($e->getMessage());return 1;}
        // Prevent recursion: the relay itself uses the original external HTTPS sources.
        config(['crm.clock_relay_port'=>0]);$clock=new InternetAttendanceClock();
        $server=@stream_socket_server('tcp://127.0.0.1:'.$port,$errno,$error,STREAM_SERVER_BIND|STREAM_SERVER_LISTEN,stream_context_create(['socket'=>['backlog'=>128]]));
        if(!$server){$this->error('Could not bind local clock relay. Check the port and existing process.');return 1;}
        $this->info('Verified attendance clock relay listening on loopback. Keep this process running.');
        $retryAt=0;$warmAt=0;
        try{while(true){
            // Warm a sample proactively; requests use the same persistent monotonic clock.
            $tick=hrtime(true);
            if($tick>=$warmAt&&$tick>=$retryAt){try{$clock->now();$retryAt=0;}catch(\RuntimeException $e){$retryAt=hrtime(true)+10000000000;}$warmAt=hrtime(true)+1000000000;}
            $client=@stream_socket_accept($server,1);if(!$client)continue;
            try{stream_set_timeout($client,1);$line=fgets($client,256);$nonce=is_string($line)?AttendanceClockRelay::authenticate($line,$key):null;
                if(!$nonce||hrtime(true)<$retryAt)continue;
                try{$sample=$clock->relaySample();$response=AttendanceClockRelay::response($sample,$nonce,$key);fwrite($client,$response);}catch(\RuntimeException $e){$retryAt=hrtime(true)+10000000000;}
            }finally{fclose($client);}
        }}finally{fclose($server);}
    }
}
