<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const INDEXES = [
        'crm_call_hist_caller' => ['caller_id','created_at','id'],
        'crm_call_hist_callee' => ['callee_id','created_at','id'],
        'crm_call_hist_time' => ['created_at','id'],
    ];
    public function up(): void {
        foreach (self::INDEXES as $name => $columns) {
            if (!Schema::hasIndex('crm_calls',$name)) {
                Schema::table('crm_calls',fn(Blueprint $table) => $table->index($columns,$name));
            }
        }
    }
    public function down(): void {
        foreach (self::INDEXES as $name => $columns) {
            if (Schema::hasIndex('crm_calls',$name)) {
                Schema::table('crm_calls',fn(Blueprint $table) => $table->dropIndex($name));
            }
        }
    }
};
