<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Message extends Model {protected $guarded=[];protected $hidden=['attachment_path'];protected function casts():array{return ['read_at'=>'datetime','delivered_at'=>'datetime','edited_at'=>'datetime','deleted_at'=>'datetime','attachment_size'=>'integer'];}public function scopeBetween($q,$a,$b){return $q->where(fn($q)=>$q->where(fn($q)=>$q->where('sender_id',$a)->where('recipient_id',$b))->orWhere(fn($q)=>$q->where('sender_id',$b)->where('recipient_id',$a)));}}
