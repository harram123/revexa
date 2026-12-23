<?php
namespace App\Events;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;use Illuminate\Broadcasting\PrivateChannel;
class ChatChanged implements ShouldBroadcastNow {public function __construct(private array $ids,private string $kind='message'){}public function broadcastOn():array{return array_map(fn($id)=>new PrivateChannel('users.'.$id),array_unique($this->ids));}public function broadcastAs():string{return 'chat.changed';}public function broadcastWith():array{return ['changed'=>true,'kind'=>$this->kind];}}
