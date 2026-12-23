<?php
namespace App\Http\Middleware;

use App\Services\IncrementalRead as Sync;
use Closure;
use Illuminate\Http\Request;

class IncrementalRead
{
    public function handle(Request $request, Closure $next)
    {
        // Always execute existing authentication, authorization, validation and read logic first.
        $response=$next($request);
        $header=$request->header('X-CRM-Delta');
        if (!$request->isMethod('GET') || !$request->user() || !is_string($header) || strlen($header)>Sync::HEADER_LIMIT ||
            !Sync::supports(substr($request->path(),4)) || $response->getStatusCode()!==200 ||
            !str_contains((string)$response->headers->get('Content-Type'),'application/json')) return $response;
        try {
            $content=$response->getContent();
            if (!is_string($content) || strlen($content)>512000) return $response;
            $data=json_decode($content,false,64,JSON_THROW_ON_ERROR);
            $envelope=Sync::response($data,$header);
            $body=json_encode($envelope,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION);
        } catch (\Throwable $e) {
            // Delta negotiation is optional; the original authorized JSON remains usable.
            return $response;
        }
        $response->setContent($body);
        $response->headers->set('X-CRM-Delta','1');
        $response->headers->set('Cache-Control','private, no-store');
        $response->headers->remove('Content-Length');
        $response->headers->remove('ETag');
        return $response;
    }
}
