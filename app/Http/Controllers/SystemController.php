<?php
namespace App\Http\Controllers;
use App\Services\SystemHealth;
use Illuminate\Http\Request;
class SystemController
{
    public function health(Request $r){abort_unless($r->user()->role==='admin',403);return ['checks'=>SystemHealth::checks()];}
}
