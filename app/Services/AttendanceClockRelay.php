<?php
namespace App\Services;

use RuntimeException;

/** Optional same-host clock relay. No wall-clock fallback, remote hosts or unsigned samples. */
final class AttendanceClockRelay
{
    public static function configured(): bool {return (int)config('crm.clock_relay_port',0)!==0;}
    public static function credentials(): array
    {
        $port=(int)config('crm.clock_relay_port',0);$key=(string)config('crm.clock_relay_key','');
        if($port<1024||$port>65535||strlen($key)<32)throw new RuntimeException('Clock relay configuration is invalid.');
        return [$port,$key];
    }
    public static function request(string $nonce,string $key):string
    {return $nonce.' '.hash_hmac('sha256','request|'.$nonce,$key)."\n";}
    public static function authenticate(string $line,string $key):?string
    {
        if(!preg_match('/^([a-f0-9]{32}) ([a-f0-9]{64})\n$/D',$line,$m))return null;
        return hash_equals(self::request($m[1],$key),$line)?$m[1]:null;
    }
    public static function response(array $sample,string $nonce,string $key):string
    {
        $body=json_encode([$nonce,$sample['epoch'],$sample['source'],$sample['remaining_ms']],JSON_THROW_ON_ERROR);
        return $body.' '.hash_hmac('sha256','response|'.$body,$key)."\n";
    }
    public static function verify(string $line,string $nonce,string $key,int $roundTripMs):array
    {
        if(!preg_match('/^(.*) ([a-f0-9]{64})\n$/D',$line,$m)||!hash_equals(hash_hmac('sha256','response|'.$m[1],$key),$m[2]))throw new RuntimeException('Invalid clock relay response.');
        $v=json_decode($m[1],true);
        if(!is_array($v)||!array_is_list($v)||count($v)!==4||$v[0]!==$nonce||!is_int($v[1])||$v[1]<1577836800||$v[1]>=4102444800||!is_string($v[2])||!in_array($v[2],['Cloudflare HTTPS','Google HTTPS','Cloudflare HTTPS (short holdover)','Google HTTPS (short holdover)'],true)||!is_int($v[3])||$v[3]>300000||$roundTripMs<0||$v[3]<=$roundTripMs)throw new RuntimeException('Clock relay returned an invalid or expired sample.');
        return ['epoch'=>$v[1],'source'=>$v[2],'remaining_ms'=>min(2000,$v[3]-$roundTripMs)];
    }
    public static function read():array
    {
        [$port,$key]=self::credentials();$start=hrtime(true);$nonce=bin2hex(random_bytes(16));
        $socket=@stream_socket_client('tcp://127.0.0.1:'.$port,$errno,$error,0.25,STREAM_CLIENT_CONNECT);
        if(!$socket)throw new RuntimeException('Verified clock relay is unavailable.');
        try{
            stream_set_timeout($socket,2);$request=self::request($nonce,$key);
            if(fwrite($socket,$request)!==strlen($request))throw new RuntimeException('Clock relay request failed.');
            $line=fgets($socket,1024);
            if(!is_string($line))throw new RuntimeException('Clock relay did not return a verified sample.');
            $elapsed=(int)ceil((hrtime(true)-$start)/1000000);
            if($elapsed>2500)throw new RuntimeException('Clock relay response timed out.');
            return self::verify($line,$nonce,$key,$elapsed);
        }finally{fclose($socket);}
    }
}
