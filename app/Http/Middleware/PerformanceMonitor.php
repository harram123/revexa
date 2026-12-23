<?php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** Sample slow API requests. Never log URLs, request bodies, SQL text, bindings or account IDs. */
final class PerformanceMonitor
{
    public function handle(Request $request,Closure $next)
    {
        $rate=max(0,min(100,(int)config('crm.performance_sample_percent',10)));
        if(!$request->is('api/*')||$rate===0||random_int(1,100)>$rate)return $next($request);
        $start=hrtime(true);$response=null;
        $request->attributes->set('crm.performance',['queries'=>0,'sql_ms'=>0.0,'max_sql_ms'=>0.0,'slow_queries'=>0,'slowest_fingerprint'=>null]);
        try{return $response=$next($request);}
        finally{
            $ms=(hrtime(true)-$start)/1000000;$stats=$request->attributes->get('crm.performance',[]);$request->attributes->remove('crm.performance');
            if($ms>=max(100,(int)config('crm.slow_request_ms',1000))||($stats['slow_queries']??0)>0){
                try{Log::build(['driver'=>'daily','path'=>storage_path('logs/crm-performance.log'),'days'=>14,'level'=>'warning'])->warning('Slow CRM API sample',[
                    'route'=>$request->route()?->uri()??'unmatched-api','method'=>$request->method(),'status'=>$response?->getStatusCode(),
                    'elapsed_ms'=>round($ms,1),'sample_percent'=>$rate,'queries'=>$stats['queries']??0,'sql_ms'=>round($stats['sql_ms']??0,1),
                    'max_sql_ms'=>round($stats['max_sql_ms']??0,1),'slow_queries'=>$stats['slow_queries']??0,'slowest_fingerprint'=>$stats['slowest_fingerprint']??null,
                ]);}catch(\Throwable $ignored){/* Monitoring must never break attendance or expose errors. */}
            }
        }
    }
}
