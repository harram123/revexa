<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

class CrmCall extends Model
{
    protected $table = 'crm_calls';
    protected $guarded = [];
    protected $keyType = 'string';
    public $incrementing = false;
    protected $hidden = ['caller_device','callee_device','offer','answer'];
    protected function casts(): array {
        return ['caller_id'=>'integer','callee_id'=>'integer','offer'=>'encrypted','answer'=>'encrypted','caller_seen'=>'datetime','callee_seen'=>'datetime','ring_until'=>'datetime','accepted_at'=>'datetime','ended_at'=>'datetime','caller_connected_at'=>'datetime','callee_connected_at'=>'datetime','connected_at'=>'datetime','negotiation'=>'integer','restart_count'=>'integer','connection_tracking'=>'boolean'];
    }
    public function scopeOpen(Builder $q): Builder { return $q->whereIn('state',['ringing','accepted']); }
    public function scopeForUser(Builder $q,int $id): Builder { return $q->where(fn($b)=>$b->where('caller_id',$id)->orWhere('callee_id',$id)); }
    public function expire(): bool {
        if ($this->state==='ringing' && $this->ring_until->lte(now())) { $this->finish('missed'); return true; }
        if ($this->state==='accepted' && ($this->caller_seen->lt(now()->subSeconds(75)) || !$this->callee_seen || $this->callee_seen->lt(now()->subSeconds(75)))) { $this->finish('expired'); return true; }
        return false;
    }
    public function finish(string $state='ended'): void {
        $this->forceFill(['state'=>$state,'ended_at'=>now(),'offer'=>null,'answer'=>null,'caller_device'=>null,'callee_device'=>null])->save();
    }
}
