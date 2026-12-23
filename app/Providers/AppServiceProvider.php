<?php
namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Vite;
use Illuminate\Cache\RateLimiting\Limit;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(\App\Services\AttendanceClock::class, \App\Services\InternetAttendanceClock::class);
    }

    public function boot(): void
    {
        // Public brand only; keep environment, session cookies and mail address intact.
        config(['app.name'=>'VMA SERVICES','mail.from.name'=>'VMA SERVICES']);
        // Only the local Vite process writes the private development marker.
        // Ignore public/hot left over from older releases.
        Vite::useHotFile(storage_path($this->app->isLocal()
            ? 'framework/vite.hot'
            : 'framework/production-vite-disabled.hot'));
        // One lightweight listener; collect only for sampled requests and never retain SQL/bindings.
        \Illuminate\Support\Facades\DB::listen(function(\Illuminate\Database\Events\QueryExecuted $query){
            if(!app()->bound('request'))return;
            $attributes=request()->attributes;$stats=$attributes->get('crm.performance');if(!is_array($stats))return;
            $ms=(float)$query->time;$stats['queries']++;$stats['sql_ms']+=$ms;
            if($ms>=$stats['max_sql_ms']){$stats['max_sql_ms']=$ms;$stats['slowest_fingerprint']=hash('sha256',$query->sql);}
            if($ms>=max(10,(int)config('crm.slow_query_ms',250)))$stats['slow_queries']++;
            $attributes->set('crm.performance',$stats);
        });
        $key = fn ($request) => (string)($request->user()?->id ?? $request->ip());
        RateLimiter::for('crm-login', fn ($r) => [Limit::perMinute(6)->by('account:'.hash('sha256',strtolower(trim((string)$r->input('email')))).':'.$r->ip()),Limit::perMinute(20)->by('account-wide:'.hash('sha256',strtolower(trim((string)$r->input('email'))))),Limit::perMinute(100)->by('ip:'.$r->ip())]);
        RateLimiter::for('crm-forgot', fn ($r) => [Limit::perMinute(2)->by('reset:'.hash('sha256',strtolower(trim((string)$r->input('email'))))),Limit::perMinute(15)->by('ip:'.$r->ip())]);
        RateLimiter::for('crm-mfa', fn ($r) => [Limit::perMinutes(5,10)->by('challenge:'.($r->session()->get('crm.mfa.id')??$r->ip())),Limit::perMinute(40)->by('ip:'.$r->ip())]);
        RateLimiter::for('profile-photo-write', fn ($r) => Limit::perMinute(10)->by($key($r)));
        RateLimiter::for('crm-call-ice', fn ($r) => Limit::perMinute(12)->by($key($r)));
        RateLimiter::for('crm-call-start', fn ($r) => Limit::perMinute(8)->by($key($r)));
        RateLimiter::for('crm-call-poll', fn ($r) => Limit::perMinute(90)->by($key($r)));
        RateLimiter::for('crm-call-action', fn ($r) => Limit::perMinute(40)->by($key($r)));
        RateLimiter::for('crm-message-alerts', fn ($r) => Limit::perMinute(60)->by($key($r)));
        RateLimiter::for('chat-read', fn ($r) => Limit::perMinute(180)->by($key($r)));
        RateLimiter::for('chat-actions', fn ($r) => Limit::perMinute(120)->by($key($r)));
        RateLimiter::for('chat-files', fn ($r) => Limit::perMinute(180)->by($key($r)));
        RateLimiter::for('messages', function ($r) use ($key) {
            $limits = [Limit::perMinute(90)->by('message:'.$key($r))];
            if ($r->hasFile('attachment')) $limits[] = Limit::perMinute(12)->by('upload:'.$key($r));
            return $limits;
        });
    }
}
