<?php
namespace App\Http\Middleware;

use App\Services\SessionSecurity;
use Closure;
use Illuminate\Http\Request;

class EnsureActiveSession
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if ($user && ($user->status !== 'active' || !SessionSecurity::valid($request,$user))) {
            $inactive = $user->status !== 'active';
            SessionSecurity::clear($request);
            if ($request->is('api/me','api/logout')) return $next($request);
            if ($request->is('api/*','broadcasting/auth') || $request->expectsJson()) {
                return response()->json(['message'=>$inactive?'Your account is not active.':'Your session has been revoked.','code'=>$inactive?'ACCOUNT_INACTIVE':'SESSION_REVOKED'], $inactive?403:401);
            }
        }
        // Guard against an old tab submitting actions under another account's newly shared session cookie.
        // The header is a consistency check, not authentication; legacy/API test clients may omit it.
        if ($request->hasHeader('X-CRM-User') && (string)$request->header('X-CRM-User')!==(string)$request->user()?->id) {
            return response()->json(['message'=>'Your account session changed. Sign in again.','code'=>'SESSION_CHANGED'],409);
        }
        return $next($request);
    }
}
