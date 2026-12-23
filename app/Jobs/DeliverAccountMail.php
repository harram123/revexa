<?php
namespace App\Jobs;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\{ShouldBeEncrypted,ShouldQueue};
use Illuminate\Support\Facades\{DB,Mail,Password};

class DeliverAccountMail implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;
    public int $tries=3;
    public int $timeout=25;
    public array $backoff=[30,120];

    public function __construct(public int $deliveryId,private int $userId,private string $kind,private string $token,private string $email) {}

    public function middleware():array
    {
        // Protect delivery from overlapping workers; SMTP itself cannot guarantee exactly-once delivery.
        return [(new \Illuminate\Queue\Middleware\WithoutOverlapping('crm-mail:'.$this->deliveryId))->releaseAfter(15)->expireAfter(90)];
    }

    public function failed(?\Throwable $error):void
    {
        DB::table('crm_mail_deliveries')->where('id',$this->deliveryId)->whereIn('status',['pending','failed'])->update(['status'=>'failed','updated_at'=>now()]);
    }

    public function handle(): void
    {
        $row=DB::table('crm_mail_deliveries')->where('id',$this->deliveryId)->first();
        if (!$row || $row->status==='sent') return;
        $u=User::find($this->userId);
        $valid=$u && $u->email===$this->email && ($this->kind==='invite'
            ? $u->status==='invited' && DB::table('invitations')->where('user_id',$u->id)->where('token_hash',hash('sha256',$this->token))->where('expires_at','>',now())->exists()
            : $u->status==='active' && Password::broker()->tokenExists($u,$this->token));
        if (!$valid) {$this->status('superseded');return;}
        $this->status('pending');
        DB::table('crm_mail_deliveries')->where('id',$this->deliveryId)->increment('attempts');
        if (in_array(config('mail.default'),['log','array',null],true)) {$this->status('not_configured');return;}
        $base=rtrim(config('app.url'),'/');
        $url=$this->kind==='invite'?$base.'/activate/'.$this->token:$base.'/reset-password?'.http_build_query(['token'=>$this->token,'email'=>$this->email]);
        try {
            Mail::raw($this->kind==='invite'?"Hello {$u->name},\n\nActivate your VMA SERVICES account: {$url}\nThis single-use invitation expires in 48 hours.":"Reset your VMA SERVICES password: {$url}",fn($m)=>$m->to($this->email)->subject($this->kind==='invite'?'Activate your VMA SERVICES account':'VMA SERVICES password reset'));
            $this->status('sent');
        } catch (\Throwable $error) {
            // Queued attempts remain pending until retries are exhausted; synchronous callers mark failure.
            // Do not log transport exception bodies containing credentials or reset URLs.
            throw new \RuntimeException('Account email delivery failed. Check the configured mail transport.');
        }
    }

    private function status(string $status):void
    {
        DB::table('crm_mail_deliveries')->where('id',$this->deliveryId)->update(['status'=>$status,'updated_at'=>now()]);
    }
}
