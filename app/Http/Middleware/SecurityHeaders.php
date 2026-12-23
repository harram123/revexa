<?php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class SecurityHeaders
{
    public function handle(Request $r, Closure $next)
    {
        $response = $next($r);
        foreach ([
            'X-Content-Type-Options'=>'nosniff','X-Frame-Options'=>'DENY',
            'Referrer-Policy'=>'no-referrer','Permissions-Policy'=>'camera=(self), microphone=(self), geolocation=()',
            'Cross-Origin-Opener-Policy'=>'same-origin',
        ] as $k=>$v) if (!$response->headers->has($k)) $response->headers->set($k,$v);
        if (app()->environment('production')) {
            if (!$response->headers->has('Content-Security-Policy')) $response->headers->set('Content-Security-Policy',"default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' blob: data:; media-src 'self' blob:; connect-src 'self' wss:; object-src 'none'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
            if ($r->isSecure()) $response->headers->set('Strict-Transport-Security','max-age=31536000');
        }
        if ($r->is('api/*','broadcasting/auth') || str_contains((string)$response->headers->get('Content-Type'),'text/html')) {
            if (!$response->headers->has('Cache-Control') || !$r->is('api/profile-photos/*')) $response->headers->set('Cache-Control','private, no-store');
        }
        return $response;
    }
}
