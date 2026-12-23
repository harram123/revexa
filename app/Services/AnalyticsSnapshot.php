<?php
namespace App\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;

/** A scoped analytics snapshot with one builder per key. Not used for authorization or attendance writes. */
final class AnalyticsSnapshot
{
    public static function get(string $key,int $ttl,bool $manual,callable $build):array
    {
        $cache=cache();$ttl=max(10,min(300,$ttl));
        $read=fn()=>$cache->get($key);
        $fresh=fn($v)=>is_array($v)&&isset($v['expires'],$v['value'])&&$v['expires']>time();
        $current=$read();
        // Manual refresh remains fresh; concurrent refreshes reuse a build completed while waiting.
        // The existing route throttle bounds explicit refresh traffic.
        if(!$manual&&$fresh($current))return $current['value'];
        $lock=$cache->lock($key.':build',60);
        try{return $lock->block(3,function()use($read,$fresh,$manual,$current,$cache,$key,$ttl,$build){
            $next=$read();
            if($fresh($next)&&(!$manual||($next['built']??null)!==($current['built']??null)))return $next['value'];
            $value=$build();
            $cache->put($key,['built'=>bin2hex(random_bytes(8)),'expires'=>time()+$ttl,'value'=>$value],$ttl);
            return $value;
        });}catch(LockTimeoutException $e){
            $next=$read();if($fresh($next))return $next['value'];
            abort(503,'Analytics are being synchronized. Please retry shortly.');
        }
    }
}
