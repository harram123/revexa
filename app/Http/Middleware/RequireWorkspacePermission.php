<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
final class RequireWorkspacePermission
{
    public function handle(Request $request,Closure $next,string ...$permissions)
    {
        $user=$request->user();
        foreach($permissions as $key) {
            if(!$user || $user->status!=='active' || !$user->allowsWorkspace($key))
                return response()->json(['message'=>'This action is not allowed by your workspace permissions.','code'=>'PERMISSION_DENIED'],403);
        }
        return $next($request);
    }
}
