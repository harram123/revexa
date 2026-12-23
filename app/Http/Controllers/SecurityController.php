<?php
namespace App\Http\Controllers;

use App\Models\User;
use App\Services\{SessionSecurity,Totp};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth,Crypt,DB,Hash};

class SecurityController
{
    private function log(User $u,string $action,array $details=[]): void
    {
        DB::table('activity_logs')->insert(['user_id'=>$u->id,'action'=>$action,'details'=>json_encode($details),'created_at'=>now(),'updated_at'=>now()]);
    }

    // Run only with the user row locked. A TOTP or recovery code cannot be replayed.
    private function consume(User $u,string $code): bool
    {
        if (!$u->totp_secret) return false;
        $code = trim($code);
        if (preg_match('/^\d{6}$/D',$code)) {
            $step=Totp::match(Crypt::decryptString($u->totp_secret),$code,$u->totp_last_counter===null?null:(int)$u->totp_last_counter);
            if ($step===null) return false;
            $u->forceFill(['totp_last_counter'=>$step])->save();
            return true;
        }
        $hash=hash('sha256',strtolower(str_replace(['-',' '],'',$code)));
        $hashes=json_decode($u->totp_recovery_hashes??'[]',true)?:[];
        foreach ($hashes as $i=>$stored) if (hash_equals($stored,$hash)) {
            unset($hashes[$i]);$u->forceFill(['totp_recovery_hashes'=>json_encode(array_values($hashes))])->save();return true;
        }
        return false;
    }

    public function challenge(Request $r)
    {
        $d=$r->validate(['code'=>'required|string|max:40']);
        $pending=$r->session()->get('crm.mfa');
        abort_unless($pending && $pending['expires']>=time() && $pending['attempts']<5,422,'Login challenge expired. Sign in again.');
        $pending['attempts']++;$r->session()->put('crm.mfa',$pending);
        $u=DB::transaction(function()use($pending,$d){
            $u=User::lockForUpdate()->find($pending['id']);
            if (!$u || $u->status!=='active' || (int)$u->session_version!==$pending['version'] || !hash_equals($pending['proof'],hash_hmac('sha256',(string)$u->getAuthPassword(),(string)config('app.key'))) || !$this->consume($u,$d['code'])) return null;
            return $u;
        });
        if (!$u) { if ($pending['attempts']>=5) $r->session()->forget('crm.mfa'); abort(422,'Invalid or expired verification code.'); }
        $r->session()->forget('crm.mfa');Auth::login($u);$r->session()->regenerate();SessionSecurity::stamp($r,$u);$this->log($u,'login.mfa');
        return ['user'=>$u,'csrf'=>csrf_token()];
    }

    public function start(Request $r)
    {
        $r->validate(['current_password'=>'required|string|current_password']);
        abort_if($r->user()->totp_secret,409,'Authenticator already enabled.');
        $secret=Totp::secret();
        $r->session()->put('crm.totp_setup',['secret'=>Crypt::encryptString($secret),'id'=>(int)$r->user()->id,'expires'=>time()+600]);
        return ['secret'=>$secret,'issuer'=>'VMA SERVICES','account'=>$r->user()->email];
    }

    public function enable(Request $r)
    {
        $d=$r->validate(['code'=>'required|string|size:6','current_password'=>'required|string|current_password']);
        $pending=$r->session()->get('crm.totp_setup');
        abort_unless($pending && $pending['id']===(int)$r->user()->id && $pending['expires']>=time(),422,'Setup expired. Start again.');
        $secret=Crypt::decryptString($pending['secret']);$counter=Totp::match($secret,$d['code']);abort_if($counter===null,422,'Invalid authenticator code.');
        $codes=[];$hashes=[];
        for($i=0;$i<8;$i++){ $raw=bin2hex(random_bytes(10));$codes[]=implode('-',str_split($raw,5));$hashes[]=hash('sha256',$raw); }
        $u=DB::transaction(function()use($r,$pending,$counter,$hashes){
            $u=User::lockForUpdate()->findOrFail($r->user()->id);
            abort_if($u->totp_secret || $u->status!=='active',409,'Account changed.');
            abort_unless(SessionSecurity::valid($r,$u),401);
            $u->forceFill(['totp_secret'=>$pending['secret'],'totp_last_counter'=>$counter,'totp_recovery_hashes'=>json_encode($hashes)])->save();
            SessionSecurity::revoke($u,$r->session()->getId());return $u;
        });
        $r->session()->forget('crm.totp_setup');$r->session()->regenerate();SessionSecurity::stamp($r,$u);$this->log($u,'security.2fa_enabled');
        return ['recovery_codes'=>$codes,'user'=>$u,'csrf'=>csrf_token()];
    }

    public function disable(Request $r)
    {
        $d=$r->validate(['current_password'=>'required|string|current_password','code'=>'required|string|max:40']);
        $u=DB::transaction(function()use($r,$d){
            $u=User::lockForUpdate()->findOrFail($r->user()->id);
            abort_unless(SessionSecurity::valid($r,$u)&&$u->status==='active',401);
            abort_unless($this->consume($u,$d['code']),422,'Invalid or already-used verification code.');
            $u->forceFill(['totp_secret'=>null,'totp_last_counter'=>null,'totp_recovery_hashes'=>null])->save();SessionSecurity::revoke($u,$r->session()->getId());return $u;
        });
        $r->session()->regenerate();SessionSecurity::stamp($r,$u);$this->log($u,'security.2fa_disabled');return ['user'=>$u,'csrf'=>csrf_token()];
    }

    public function sessions(Request $r)
    {
        $u=$r->user();$supported=config('session.driver')==='database';
        $rows=$supported?DB::connection(config('session.connection'))->table(config('session.table','sessions'))->where('user_id',$u->id)->where('last_activity','>=',time()-(int)config('session.lifetime',120)*60)->orderByDesc('last_activity')->limit(50)->get(['id','ip_address','user_agent','last_activity'])->map(fn($s)=>['current'=>hash_equals($r->session()->getId(),$s->id),'ip_address'=>$s->ip_address,'device'=>mb_substr((string)$s->user_agent,0,180),'last_activity'=>$s->last_activity]):[];
        return ['supported'=>$supported,'sessions'=>$rows,'two_factor_enabled'=>(bool)$u->totp_secret];
    }

    public function revokeOthers(Request $r)
    {
        $r->validate(['current_password'=>'required|string|current_password']);
        $u=DB::transaction(function()use($r){$u=User::lockForUpdate()->findOrFail($r->user()->id);abort_unless(SessionSecurity::valid($r,$u)&&$u->status==='active',401);SessionSecurity::revoke($u,$r->session()->getId());return $u;});
        $r->session()->regenerate();SessionSecurity::stamp($r,$u);$this->log($u,'security.sessions_revoked');return ['ok'=>true,'csrf'=>csrf_token()];
    }

    public function revokePerson(Request $r,User $p)
    {
        $u=$r->user();abort_unless($u->role==='admin'&&in_array($p->role,['hr','employee'],true)||$u->role==='hr'&&$p->role==='employee',403);
        \App\Services\DepartmentAccess::check($u,$p);
        $r->validate(['current_password'=>'required|string|current_password']);
        DB::transaction(function()use($p){SessionSecurity::revoke(User::lockForUpdate()->findOrFail($p->id));});$this->log($u,'security.person_sessions_revoked',['target'=>$p->id]);return ['ok'=>true];
    }
}
