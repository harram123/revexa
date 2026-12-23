<?php
namespace App\Console\Commands;
use App\Models\Message;
use App\Services\ImageOptimizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB,Storage};

class CrmMaintenance extends Command
{
    protected $signature='crm:maintenance {--apply : Actually apply the configured retention policy} {--batch=500 : Maximum rows per category per run}';
    protected $description='Preview or apply explicitly configured CRM retention; never delete active messages or users';
    public function handle(): int
    {
        $apply=(bool)$this->option('apply');$batch=max(1,min(1000,(int)$this->option('batch')));
        $days=(int)config('crm.activity_retention_days');
        if($days>0){$ids=DB::table('activity_logs')->where('created_at','<',now()->subDays(max(1,$days)))->orderBy('created_at')->orderBy('id')->limit($batch)->pluck('id');$n=$apply?DB::table('activity_logs')->whereIn('id',$ids)->where('created_at','<',now()->subDays($days))->delete():$ids->count();$this->info(($apply?'Pruned':'Eligible in this batch:').' activity logs '.$n);}else $this->line('Activity retention disabled.');
        $days=(int)config('crm.deleted_attachment_retention_days');
        if($days<=0){$this->line('Deleted-attachment retention disabled.');return self::SUCCESS;}
        $ids=Message::whereNotNull('deleted_at')->where('deleted_at','<',now()->subDays($days))->whereNotNull('attachment_path')->orderBy('deleted_at')->orderBy('id')->limit($batch)->pluck('id');
        $n=0;$skipped=0;$disk=Storage::disk('local');
        foreach($ids as $id){
            try{
                $changed=DB::transaction(function()use($id,$disk,$apply,$days){
                    $m=Message::lockForUpdate()->find($id);if(!$m||!$m->deleted_at||$m->deleted_at>=now()->subDays($days)||!$m->attachment_path)return false;
                    $path=$m->attachment_path;
                    // Only generated chat paths. Legacy/unknown/shared paths are never removed automatically.
                    if(!preg_match('~^chat/[a-f0-9-]{36}\.[a-z0-9]{1,8}$~D',$path)||Message::where('attachment_path',$path)->where('id','!=',$m->id)->exists())return false;
                    if(!$apply)return true;
                    $thumb=ImageOptimizer::thumbnailPath($path);
                    if($thumb&&$disk->exists($thumb)&&!$disk->delete($thumb))return false;
                    if($disk->exists($path)&&!$disk->delete($path))return false;
                    // Preserve message history, body, original filename and deletion record.
                    $m->update(['attachment_path'=>null]);return true;
                });
                if($changed)$n++;else $skipped++;
            }catch(\Throwable $e){$skipped++;report(new \RuntimeException('CRM attachment maintenance failed for a deleted message.'));}
        }
        $this->info(($apply?'Purged':'Eligible in this batch:').' deleted attachments '.$n.'; skipped '.$skipped);return self::SUCCESS;
    }
}
