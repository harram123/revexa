<?php
namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class SessionSecurity
{
    public static function stamp(Request $r, User $u): void
    {
        $r->session()->put('crm.auth', [
            'id'=>(int)$u->id, 'version'=>(int)$u->session_version,
            'proof'=>hash_hmac('sha256',(string)$u->getAuthPassword(),(string)config('app.key')),
        ]);
    }

    public static function valid(Request $r, User $u): bool
    {
        $stamp = $r->session()->get('crm.auth');
        if (!$stamp || (int)($stamp['id']??0) !== (int)$u->id) {
            // Existing sessions may migrate once, unless this account has already been revoked.
            if ((int)$u->session_version !== 0) return false;
            self::stamp($r,$u);
            return true;
        }
        return (int)($stamp['version']??-1) === (int)$u->session_version
            && hash_equals(hash_hmac('sha256',(string)$u->getAuthPassword(),(string)config('app.key')), (string)($stamp['proof']??''));
    }

    public static function clear(Request $r): void
    {
        Auth::guard()->logoutCurrentDevice();
        $r->session()->invalidate();
        $r->session()->regenerateToken();
    }

    // Call inside a user row lock and transaction. No assumptions about session driver.
    public static function revoke(User $u, ?string $except = null): void
    {
        $u->forceFill(['session_version'=>(int)$u->session_version+1,'remember_token'=>null])->save();
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table(config('session.table','sessions'))
                ->where('user_id',$u->id)->when($except,fn($q)=>$q->where('id','!=',$except))->delete();
        }
    }
}
