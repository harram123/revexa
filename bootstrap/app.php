<?php
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Configuration\Exceptions;
return Application::configure(basePath: dirname(__DIR__))->withRouting(web: __DIR__.'/../routes/web.php',commands: __DIR__.'/../routes/console.php',channels: __DIR__.'/../routes/channels.php',health:'/up')->withMiddleware(function(Middleware $m){$m->redirectGuestsTo('/');$m->alias(['crm.permission'=>\App\Http\Middleware\RequireWorkspacePermission::class]);$m->trimStrings(except: ['sdp']); // Preserve WebRTC SDP line endings.
    $m->web(append:[\App\Http\Middleware\EnsureActiveSession::class]);$m->append(\App\Http\Middleware\SecurityHeaders::class);$m->append(\App\Http\Middleware\PerformanceMonitor::class);})->withExceptions(function(Exceptions $e){})->create();
