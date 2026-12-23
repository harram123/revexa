<?php
namespace App\Console\Commands;

use App\Services\LoadTestGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB,Hash};

final class CrmLoadTestFixture extends Command
{
    protected $signature='crm:load-test-fixture {--employees=1000} {--apply}';
    protected $description='Create isolated, synthetic employee accounts for local HTTP benchmarks';
    public function handle():int
    {
        if(!LoadTestGuard::allowed()){$this->error('Refused: enable CRM_LOAD_TEST only in a disposable local crm_loadtest database.');return 1;}
        $count=(int)$this->option('employees');if(!in_array($count,[100,500,1000],true)){$this->error('Use 100, 500 or 1000 employees.');return 1;}
        if(DB::table('users')->exists()){$this->error('Fixture requires an empty, migrated disposable database. No existing users were changed.');return 1;}
        if(!$this->option('apply')){$this->info('Preview: one fixture admin and '.$count.' fixture employees, with schedules and synthetic open attendance. Use --apply on this disposable database only.');return 0;}
        $password=$this->secret('Choose a test-only password (12-72 bytes, not a real account password)');
        if(!is_string($password)||strlen($password)<12||strlen($password)>72){$this->error('Invalid test password.');return 1;}
        $hash=Hash::make($password);unset($password);
        $now=now('UTC');$date=$now->toDateString();$stamp=$now->toDateTimeString();$start=$date.' 00:00:00';$end=$date.' 23:59:00';
        $week=json_encode(array_map(fn($d)=>['day'=>$d,'start'=>'00:00','end'=>'23:59','break_minutes'=>30],range(1,7)),JSON_THROW_ON_ERROR);
        DB::transaction(function()use($count,$hash,$now,$date,$stamp,$start,$end,$week){
            if(DB::table('users')->exists())throw new \RuntimeException('Fixture database is not empty.');
            $admin=DB::table('users')->insertGetId(['name'=>'Fixture Admin','email'=>'fixture-admin@example.invalid','password'=>$hash,'role'=>'admin','status'=>'active','created_at'=>$stamp,'updated_at'=>$stamp]);
            for($i=1;$i<=$count;$i++){
                $id=DB::table('users')->insertGetId(['name'=>'Fixture Employee '.$i,'email'=>'fixture-'.$i.'@example.invalid','password'=>$hash,'role'=>'employee','status'=>'active','department'=>'Fixture','created_at'=>$stamp,'updated_at'=>$stamp]);
                $schedule=DB::table('crm_shift_schedules')->insertGetId(['user_id'=>$id,'assigned_by'=>$admin,'effective_date'=>$date,'timezone'=>'UTC','days'=>$week,'reconciled_through'=>$now->copy()->subDay()->toDateString(),'created_at'=>$stamp,'updated_at'=>$stamp]);
                if($i%5!==0&&$stamp<$end)DB::table('crm_attendances')->insert(['user_id'=>$id,'schedule_id'=>$schedule,'work_date'=>$date,'timezone'=>'UTC','shift_start'=>$start,'shift_end'=>$end,'scheduled_minutes'=>1439,'break_allowance_minutes'=>30,'clock_in'=>$start,'status'=>'in_progress','created_at'=>$stamp,'updated_at'=>$stamp]);
            }
        },3);
        $this->info('Created '.$count.' synthetic employees and one synthetic admin. No email sent. Keep this database separate and never deploy its credentials or data.');return 0;
    }
}
