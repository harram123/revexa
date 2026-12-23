<?php
use Illuminate\Support\Facades\Broadcast;
Broadcast::channel('users.{id}',fn($user,$id)=>$user->status==='active' && (int)$user->id===(int)$id);
