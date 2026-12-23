<?php
namespace App\Services;
use App\Events\ChatChanged;
use Illuminate\Support\Facades\Log;
final class RealtimeSignal {
    public static function send(array $ids,string $kind):void {
        if(in_array(config('broadcasting.default'),[null,'null'],true))return;
        app()->terminating(function()use($ids,$kind){
            try{if(cache()->get('crm:realtime:backoff'))return;}catch(\Throwable $e){}
            try{event(new ChatChanged($ids,$kind));}catch(\Throwable $e){
                // Avoid recording transport URLs, authorization tokens, SDP or huge repeated stack traces.
                try{if(cache()->add('crm:realtime:backoff',true,30))Log::warning('CRM realtime transport temporarily unavailable; clients continue bounded polling.');}catch(\Throwable $ignored){}
            }
        });
    }
}
