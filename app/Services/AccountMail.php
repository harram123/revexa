<?php
namespace App\Services;

use App\Jobs\DeliverAccountMail;
use App\Models\User;
use Illuminate\Support\Facades\{Bus,DB};

class AccountMail
{
    public static function send(User $u,string $kind,string $token): string
    {
        $id=DB::table('crm_mail_deliveries')->insertGetId(['user_id'=>$u->id,'kind'=>$kind,'status'=>'pending','created_at'=>now(),'updated_at'=>now()]);
        $job=new DeliverAccountMail($id,(int)$u->id,$kind,$token,$u->email);
        try {
            if (config('crm.mail_queue') && config('queue.default')!=='sync' && !in_array(config('mail.default'),['log','array',null],true)) {
                // Encrypted payload; a stale invitation/reset token is checked again by the worker.
                Bus::dispatch($job->onQueue('crm-mail')->afterCommit());return 'queued';
            }
            $job->handle();
            return DB::table('crm_mail_deliveries')->where('id',$id)->value('status')??'failed';
        } catch (\Throwable $e) {
            DB::table('crm_mail_deliveries')->where('id',$id)->update(['status'=>'failed','updated_at'=>now()]);
            report(new \RuntimeException('CRM account mail could not be sent or queued.'));
            return 'failed';
        }
    }
}
