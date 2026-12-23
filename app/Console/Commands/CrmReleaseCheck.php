<?php
namespace App\Console\Commands;

use App\Services\SystemHealth;
use Illuminate\Console\Command;

final class CrmReleaseCheck extends Command
{
    protected $signature='crm:release-check';
    protected $description='Read-only production readiness check; never prints environment values or changes data';
    public function handle():int
    {
        $checks=SystemHealth::checks();
        // Report duplicate variable names only, never values or full lines.
        $env=base_path('.env');$seen=[];$duplicate=[];
        if(is_readable($env))foreach(file($env,FILE_IGNORE_NEW_LINES)?:[] as $line){
            if(preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=/', $line,$match)){
                $name=$match[1];if(isset($seen[$name]))$duplicate[$name]=true;$seen[$name]=true;
            }
        }
        $checks[]=['name'=>'Environment duplicate keys','status'=>$duplicate?'warning':'ok','detail'=>$duplicate?'Review duplicate names: '.implode(', ',array_keys($duplicate)).'. Values are not displayed.':'No duplicate assignments detected in readable .env.'];
        $checks[]=['name'=>'Public directory isolation','status'=>'warning','detail'=>'Manually verify web document root ends at public/; do not expose the Laravel project root or private storage. CLI cannot verify the web server configuration.'];
        $private=storage_path('app/private');
        $public=realpath(public_path());$resolved=realpath($private);
        $isolated=$resolved!==false&&$public!==false&&$resolved!==$public&&!str_starts_with($resolved,$public.DIRECTORY_SEPARATOR)&&is_readable($private)&&is_writable($private);
        $checks[]=['name'=>'Private storage','status'=>$isolated?'ok':'warning','detail'=>'Private storage must exist, be writable and resolve outside the public directory. Web aliases still require manual verification.'];
        $cookie=config('session.http_only')===true&&in_array(config('session.same_site'),['lax','strict'],true);
        $checks[]=['name'=>'Cookie hardening','status'=>$cookie?'ok':'warning','detail'=>'Verify HTTP-only session cookies and SameSite Lax or Strict.'];
        $this->table(['Check','Status','Details'],array_map(fn($c)=>[$c['name'],$c['status'],$c['detail']],$checks));
        $required=['Database','Application mode','Application key','Frontend assets','Development hot file','HTTPS and cookie','Environment duplicate keys','Malware scanning','Attendance reconcile_heartbeat','Attendance auto_checkout_heartbeat','Verified attendance clock','Private storage','Cookie hardening'];
        $failed=array_filter($checks,fn($c)=>in_array($c['name'],$required,true)&&$c['status']!=='ok');
        $this->line('Also verify backups, credential rotation, private storage and real HTTP load on staging. No automatic cleanup or settings changes were made.');
        return $failed?self::FAILURE:self::SUCCESS;
    }
}
