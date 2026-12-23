<?php
namespace App\Http\Controllers;

use App\Models\{User,Message};
use App\Services\{AccountMail,SessionSecurity,WorkforceAttendance,WorkspacePermissions,DepartmentAccess};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth,DB,Password};
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class Crm
{
    private function active(Request $r): User
    {
        $u=$r->user();abort_unless($u&&$u->status==='active',403);return $u;
    }
    private function staff(Request $r): User
    {
        $u=$this->active($r);abort_unless(in_array($u->role,['admin','hr'],true),403);return $u;
    }
    private function log($u,$action,$details=[]): void
    {
        DB::table('activity_logs')->insert(['user_id'=>$u?->id,'action'=>$action,'details'=>json_encode($details),'created_at'=>now(),'updated_at'=>now()]);
    }
    private function passwordRules(): array
    {
        return ['required','string','min:12','max:72','confirmed',function($attr,$value,$fail){if(strlen($value)>72)$fail('Password must be at most 72 bytes.');}];
    }
    public function login(Request $r)
    {
        $d=$r->validate(['email'=>'required|email|max:190','password'=>'required|string|max:72']);
        $guard=Auth::guard();$r->session()->forget('crm.mfa');
        if(strlen($d['password'])>72 || !$guard->validate(['email'=>strtolower(trim($d['email'])),'password'=>$d['password'],'status'=>'active'])) {
            $this->log(null,'login.failed',['ip'=>$r->ip()]);
            return response()->json(['message'=>'Invalid credentials or inactive account.'],422);
        }
        $u=$guard->getLastAttempted();
        if($guard->check()) SessionSecurity::clear($r);
        if($u->totp_secret){
            $r->session()->regenerate();
            $r->session()->put('crm.mfa',['id'=>(int)$u->id,'version'=>(int)$u->session_version,'proof'=>hash_hmac('sha256',(string)$u->getAuthPassword(),(string)config('app.key')),'expires'=>time()+300,'attempts'=>0]);
            return ['mfa_required'=>true,'csrf'=>csrf_token()];
        }
        $guard->login($u);$r->session()->regenerate();SessionSecurity::stamp($r,$u);$this->log($u,'login');
        return $u;
    }
    public function logout(Request $r){SessionSecurity::clear($r);return ['ok'=>true,'csrf'=>csrf_token()];}
    public function me(Request $r){return ['user'=>$r->user()?->status==='active'?$r->user():null,'csrf'=>csrf_token(),'word_search'=>\App\Services\SearchIndex::available(),'permissions'=>$r->user()?->status==='active'?$r->user()->workspacePermissions():null];}
    public function inviteInfo(string $token)
    {
        $i=DB::table('invitations')->where('token_hash',hash('sha256',$token))->where('expires_at','>',now())->first();abort_unless($i,404);$u=User::findOrFail($i->user_id);abort_unless($u->status==='invited',404);return ['name'=>$u->name,'email'=>$u->email];
    }
    public function activate(Request $r,string $token)
    {
        $d=$r->validate(['password'=>$this->passwordRules()]);
        DB::transaction(function()use($token,$d){
            // Always acquire the user lock before the invitation lock (same order as resend).
            $hash=hash('sha256',$token);$candidate=DB::table('invitations')->where('token_hash',$hash)->first();abort_unless($candidate,404);
            $u=User::lockForUpdate()->findOrFail($candidate->user_id);$i=DB::table('invitations')->where('token_hash',$hash)->where('expires_at','>',now())->lockForUpdate()->first();abort_unless($i,404);abort_unless($u->status==='invited',409);
            $u->update(['password'=>$d['password'],'status'=>'active']);WorkforceAttendance::resume($u);DB::table('invitations')->where('id',$i->id)->delete();$this->log($u,'activated');
        },3);cache()->forget('crm:staff:stats:v1');return ['ok'=>true];
    }
    // Generate the same single-use token for email and manual setup. Only its hash
    // is persisted in the invitation table. The raw link is returned once to the
    // authorized manager and is never included in people-list responses or logs.
    private function issueInvite(User $u): array
    {
        $token=Str::random(64);$expires=now()->addHours(48);
        DB::transaction(function()use($u,$token,$expires){
            $locked=User::lockForUpdate()->findOrFail($u->id);
            abort_unless($locked->status==='invited'&&!$locked->deleted_at,409,'Only pending invitations can be renewed.');
            DB::table('invitations')->updateOrInsert(['user_id'=>$u->id],['token_hash'=>hash('sha256',$token),'expires_at'=>$expires,'created_at'=>now(),'updated_at'=>now()]);
        },3);
        return ['token'=>$token,'expires'=>$expires->toIso8601String()];
    }
    private function inviteResult(User $u,array $invite): array
    {
        // Delivery is deliberately outside the user/invitation transaction.
        // A transport or queue failure must not lose the usable manual link.
        try{$status=AccountMail::send($u,'invite',$invite['token']);}
        catch(\Throwable $e){report(new \RuntimeException('CRM invitation email unavailable.'));$status='failed';}
        return ['email_sent'=>$status==='sent','email_status'=>$status,
            'invite_url'=>rtrim((string)config('app.url'),'/').'/activate/'.$invite['token'],
            'invite_expires_at'=>$invite['expires']];
    }
    public function people(Request $r)
    {
        $u=$this->staff($r);$d=$r->validate(['q'=>'nullable|string|max:150','page'=>'nullable|integer|min:1|max:100000','cursor'=>'nullable|string|max:1000','cursor_mode'=>'nullable|boolean','status'=>['nullable',Rule::in(['active','inactive','suspended','invited','deleted','online','blocked'])],'role'=>['nullable',Rule::in(['hr','employee'])]]);
        $trash=($d['status']??null)==='deleted';if($trash)abort_unless($u->role==='admin',403);
        $q=User::query()->select('users.*')->whereIn('role',['hr','employee'])->when($u->role==='hr',fn($q)=>$q->where('role','employee'))->when($trash,fn($q)=>$q->whereNotNull('deleted_at'),fn($q)=>$q->whereNull('deleted_at'));
        \App\Services\DepartmentAccess::restrict($q,$u,'users.department');
        if(!empty($d['q'])){$like='%'.str_replace(['!','%','_'],['!!','!%','!_'],$d['q']).'%';$q->where(fn($q)=>$q->whereRaw("name LIKE ? ESCAPE '!'",[$like])->orWhereRaw("email LIKE ? ESCAPE '!'",[$like]));}
        if(($d['status']??null)==='online')$q->where('users.role','employee')->where('users.status','active')->where('users.last_seen_at','>',now()->subSeconds(90));
        elseif(($d['status']??null)==='blocked')$q->whereIn('users.status',['inactive','suspended']);
        elseif(!empty($d['status'])&&!$trash)$q->where('users.status',$d['status']);
        if(!empty($d['role']))$q->where('users.role',$d['role']);
        $q->orderByDesc('id');$page=$r->boolean('cursor_mode')?$q->cursorPaginate(25):$q->paginate(25);
        // Laravel's cursor alias resolver cannot safely inspect raw subquery expressions.
        // Attach invitation metadata after pagination, in bounded batches.
        $ids=$page->getCollection()->where('status','invited')->pluck('id');
        $latest=$ids->isEmpty()?collect():DB::table('crm_mail_deliveries')->whereIn('user_id',$ids)->where('kind','invite')->groupBy('user_id')->selectRaw('MAX(id) AS latest_id')->pluck('latest_id');
        $mail=$latest->isEmpty()?collect():DB::table('crm_mail_deliveries')->whereIn('id',$latest)->pluck('status','user_id');
        foreach($page->getCollection() as $person)$person->setAttribute('mail_status',$mail->get($person->id));
        return $page;
    }
    public function create(Request $r)
    {
        $u=$this->staff($r);$r->merge(['email'=>strtolower(trim((string)$r->input('email')))]);$d=$r->validate(['name'=>'required|string|max:150','email'=>'required|email|max:190|unique:users','role'=>['required',Rule::in($u->role==='admin'?['hr','employee']:['employee'])],'department'=>'nullable|string|max:150','designation'=>'nullable|string|max:150','phone'=>'nullable|string|max:40','employee_code'=>'nullable|string|max:40|unique:users,employee_code','joining_date'=>'nullable|date_format:Y-m-d','manager_id'=>'nullable|integer|exists:users,id']);
        
        if($u->role==='hr'&&config('crm.hr_department_scope',false))abort_unless(strlen(trim((string)$u->department))&&($d['department']??null)===$u->department,403,'Invite within your assigned department.');
        $this->validateManager($u,$d);
        $schedule=$r->input('schedule');
        if($schedule!==null){abort_unless($u->allowsWorkspace('shift.assign'),403,'Shift assignment permission required.');$r->validate(['schedule'=>'array']);abort_unless($d['role']==='employee',422,'Only employees have attendance schedules.');$schedule=WorkforceAttendance::validateSchedule($schedule);}
        [$p,$invite]=DB::transaction(function()use($u,$d,$schedule){
            $u=WorkspacePermissions::lockedStaff($u,'people.invite');
            abort_unless($u->role==='admin'||$d['role']==='employee',403);
            if($u->role==='hr'&&config('crm.hr_department_scope',false))abort_unless(strlen(trim((string)$u->department))&&($d['department']??null)===$u->department,403,'Invite within your assigned department.');
            $this->validateManager($u,$d);
            if($schedule!==null)abort_unless($u->allowsWorkspace('shift.assign'),403);
            $p=User::create($d+['status'=>'invited']);
            if($schedule!==null)WorkforceAttendance::assign($p,$u,$schedule);
            $invite=$this->issueInvite($p);
            $this->log($u,'user.invited',['target'=>$p->id]);
            return [$p,$invite];
        },3);
        cache()->forget('crm:staff:stats:v1');
        return response()->json(['user'=>$p]+$this->inviteResult($p,$invite),201);
    }
    private function validateManager(User $actor,array $data,?User $person=null):void {
        if(empty($data['manager_id']))return;
        $manager=User::findOrFail($data['manager_id']);
        abort_unless(($data['role']??$person?->role)==='employee'&&in_array($manager->role,['admin','hr'],true)&&$manager->status==='active'&&!$manager->deleted_at&&$manager->id!==$person?->id,422,'Manager must be an active Admin or HR account for an employee.');
        if($actor->role==='hr'&&config('crm.hr_department_scope',false))abort_unless($manager->id===$actor->id||$manager->role==='admin'||$manager->department===$actor->department,403,'Manager is outside your department.');
    }
    private function manage(Request $r,User $p):User
    {
        $u=$this->staff($r);abort_unless($p->role==='employee'||($u->role==='admin'&&$p->role==='hr'),403);abort_if($p->deleted_at,409,'Restore this account before managing it.');\App\Services\DepartmentAccess::check($u,$p);return $u;
    }
    public function resend(Request $r,User $p)
    {
        $u=$this->manage($r,$p);$invite=$this->issueInvite($p);$this->log($u,'invite.resent',['target'=>$p->id]);return ['user'=>$p]+$this->inviteResult($p,$invite);
    }
    public function update(Request $r,User $p)
    {
        $u=$this->manage($r,$p);$d=$r->validate(['name'=>'sometimes|required|string|max:150','department'=>'nullable|string|max:150','designation'=>'nullable|string|max:150','phone'=>'nullable|string|max:40','employee_code'=>['nullable','string','max:40',Rule::unique('users','employee_code')->ignore($p->id)],'joining_date'=>'nullable|date_format:Y-m-d','manager_id'=>'nullable|integer|exists:users,id','status'=>['sometimes',Rule::in(['active','suspended','inactive'])]]);
        $this->validateManager($u,$d,$p);
        if($u->role==='hr'&&config('crm.hr_department_scope',false)&&array_key_exists('department',$d))abort_unless($d['department']===$u->department,403,'Cannot move an employee to another department.');
        if(array_key_exists('status',$d))abort_unless($u->allowsWorkspace('people.status'),403,'Account status permission required.');
        if(array_diff(array_keys($d),['status']))abort_unless($u->allowsWorkspace('people.edit'),403,'Employee editing permission required.');
        [$p,$old]=DB::transaction(function()use($p,$d,$r,$u){
            $u=WorkspacePermissions::lockedStaff($u,'people.view');
            $p=User::lockForUpdate()->findOrFail($p->id);
            abort_unless($p->role==='employee'||($u->role==='admin'&&$p->role==='hr'),403);abort_if($p->deleted_at,409,'Restore this account before managing it.');DepartmentAccess::check($u,$p);
            if($u->role==='hr'&&config('crm.hr_department_scope',false)&&array_key_exists('department',$d))abort_unless($d['department']===$u->department,403,'Cannot move an employee to another department.');
            if(array_key_exists('status',$d))abort_unless($u->allowsWorkspace('people.status'),403);
            if(array_diff(array_keys($d),['status']))abort_unless($u->allowsWorkspace('people.edit'),403);
            $this->validateManager($u,$d,$p);
            if(isset($d['status']))abort_if($p->status==='invited'||!$p->password,409,'Complete the password setup before changing account access.');
            $old=$p->status;
            if($old==='active'&&isset($d['status'])&&$d['status']!=='active')WorkforceAttendance::closeForAccount($p,$r->user()->id);
            $p->update($d);
            if($old!=='active'&&$p->status==='active')WorkforceAttendance::resume($p);
            if($old!==$p->status){
                $p->forceFill(['last_seen_at'=>null])->save();
                Password::broker()->deleteToken($p);
                SessionSecurity::revoke($p);
            }
            return [$p,$old];
        },3);
        if($old!==$p->status){cache()->forget('crm:staff:stats:v1');$this->log($u,'user.status_changed',['target'=>$p->id,'from'=>$old,'to'=>$p->status]);}
        $this->log($u,'user.updated',['target'=>$p->id,'fields'=>array_keys($d)]);return $p;
    }
    public function profile(Request $r){$u=$this->active($r);$d=$r->validate(['name'=>'required|string|max:150','phone'=>'nullable|string|max:40']);$u->update($d);return $u;}
    public function password(Request $r)
    {
        $u=$this->active($r);$d=$r->validate(['current_password'=>'required|current_password','password'=>$this->passwordRules()]);
        $u=DB::transaction(function()use($u,$r,$d){$u=User::lockForUpdate()->findOrFail($u->id);abort_unless($u->status==='active'&&SessionSecurity::valid($r,$u),401);$u->update(['password'=>$d['password']]);SessionSecurity::revoke($u,$r->session()->getId());return $u;},3);
        $r->session()->regenerate();SessionSecurity::stamp($r,$u);$this->log($u,'password.changed');return ['ok'=>true,'csrf'=>csrf_token()];
    }
    public function sync(Request $r)
    {
        $this->active($r);
        $d=$r->validate(['heartbeat'=>'sometimes|boolean','refresh'=>'sometimes|boolean']);
        if($d['heartbeat']??false)app(ChatController::class)->heartbeat($r);
        if($d['refresh']??false)$r->headers->set('X-CRM-Refresh','1');
        $response=response()->json($this->stats($r))->header('Cache-Control','private, no-store');
        \App\Services\AttendanceMaintenance::afterResponse();
        return $response;
    }
    public function stats(Request $r)
    {
        $u=$this->active($r);$permissions=$u->workspacePermissions();$unread=\App\Services\UnreadMessages::count($u);$out=['unread'=>$unread,'permissions'=>$permissions,'permission_user_id'=>$u->id];
        if($permissions['people.view']){$scoped=$u->role==='hr'&&config('crm.hr_department_scope',false);$key='crm:staff:stats:v1'.($scoped?':'.hash('sha256',(string)$u->department):'');if($r->header('X-CRM-Refresh')==='1'&&cache()->add($key.':manual-refresh',1,3))cache()->forget($key);$out+=cache()->remember($key,15,function()use($u){$q=\App\Services\DepartmentAccess::restrict(User::where('role','employee')->whereNull('deleted_at'),$u); $counts=$q->selectRaw("COUNT(*) AS employees, COALESCE(SUM(CASE WHEN status='invited' THEN 1 ELSE 0 END),0) AS invited, COALESCE(SUM(CASE WHEN status='active' AND last_seen_at>? THEN 1 ELSE 0 END),0) AS online",[now()->subSeconds(90)])->first();return ['employees'=>(int)$counts->employees,'invited'=>(int)$counts->invited,'online'=>(int)$counts->online];});}return $out;
    }
    public function logs(Request $r)
    {
        abort_unless($this->active($r)->role==='admin',403);$r->validate(['page'=>'nullable|integer|min:1|max:100000','cursor'=>'nullable|string|max:1000','cursor_mode'=>'nullable|boolean']);$q=DB::table('activity_logs')->leftJoin('users','users.id','=','activity_logs.user_id')->select('activity_logs.*','users.name')->orderByDesc('activity_logs.id');return $r->boolean('cursor_mode')?$q->cursorPaginate(30):$q->paginate(30);
    }
    public function forgot(Request $r)
    {
        $d=$r->validate(['email'=>'required|email|max:190']);$u=User::where('email',strtolower(trim($d['email'])))->where('status','active')->first();
        if($u){$token=DB::transaction(function()use($u){$u=User::lockForUpdate()->findOrFail($u->id);return $u->status==='active'&&!Password::broker()->getRepository()->recentlyCreatedToken($u)?Password::broker()->createToken($u):null;});if($token)AccountMail::send($u,'reset',$token);}
        return ['message'=>'If an active account exists, reset instructions will be sent.'];
    }
    public function reset(Request $r)
    {
        $d=$r->validate(['email'=>'required|email|max:190','token'=>'required|string|max:255','password'=>$this->passwordRules()]);$u=User::where('email',strtolower(trim($d['email'])))->where('status','active')->first();abort_unless($u,422,'Invalid or expired reset link.');
        DB::transaction(function()use($u,$d){$u=User::lockForUpdate()->findOrFail($u->id);abort_unless($u->status==='active'&&Password::broker()->tokenExists($u,$d['token']),422,'Invalid or expired reset link.');$u->update(['password'=>$d['password']]);Password::broker()->deleteToken($u);SessionSecurity::revoke($u);$this->log($u,'password.reset');},3);return ['ok'=>true];
    }
}
