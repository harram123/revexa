<?php
namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\{DB,Schema};

/** Reuse unchanged raw rows only after a fresh, authorized SQL page projection.
 * No cached authorization, no timestamp-only comparison, no stale-on-error data.
 * The ordinary delta middleware still handles network changes and deleted rows.
 */
final class ProjectedWorkforcePage
{
    public static function paginate(Builder $query, Request $request, string $table): LengthAwarePaginator
    {
        if(!config('crm.workforce_projected_reads',true)||DB::getDriverName()!=='mysql'||!$request->hasHeader('X-CRM-Delta')||$request->header('X-CRM-Refresh')==='1')return $query->paginate(25);
        try {
            // Only tables and columns owned by the application are used in the SQL expression.
            if(!in_array($table,['crm_attendances','crm_leave_requests'],true))return $query->paginate(25);
            $grammar=$query->getGrammar();
            $columns=Schema::getColumnListing($table);
            if(!$columns)return $query->paginate(25);
            $fields=array_map(fn($column)=>$grammar->wrap('a.'.$column),$columns);
            $fields[]=$grammar->wrap('u.name');$fields[]=$grammar->wrap('u.email');
            // JSON_ARRAY preserves NULL, boundaries and empty strings; SHA2 is evaluated by MySQL/MariaDB.
            $digest='SHA2(JSON_ARRAY('.implode(',',$fields).'), 256)';
            $key='crm:projected:v1:'.hash('sha256',$request->user()->id.'|'.$table.'|'.$request->fullUrl().'|'.implode(',',$columns));
            // Avoid copying large snapshots into the production database cache. File is private, host-local;
            // Redis is used if already configured. A missing cache is always recoverable.
            $cache=cache()->store(config('cache.default')==='redis'?'redis':'file');
            $old=$cache->get($key,[]);if(!is_array($old))$old=[];
            $page=(clone $query)->select('a.id')->selectRaw($digest.' AS crm_row_revision')->paginate(25);
            $probes=$page->getCollection();$misses=[];$rows=[];$next=[];
            foreach($probes as $probe){
                $id=(int)$probe->id;$revision=$probe->crm_row_revision;
                if(!is_string($revision)||!preg_match('/^[a-fA-F0-9]{64}$/D',$revision))return $query->paginate(25);
                if(isset($old[$id])&&($old[$id]['revision']??null)===$revision&&is_array($old[$id]['row']??null))$rows[$id]=(object)$old[$id]['row'];
                else $misses[]=$id;
            }
            if($misses){
                $changed=(clone $query)->whereIn('a.id',$misses)->selectRaw($digest.' AS crm_row_revision')->get()->keyBy('id');
                foreach($probes as $probe){$id=(int)$probe->id;if(!in_array($id,$misses,true))continue;
                    $row=$changed->get($id);
                    // A concurrent edit/deletion between probe and hydration cannot produce a mixed cache revision.
                    if(!$row||$row->crm_row_revision!==$probe->crm_row_revision)return $query->paginate(25);
                    unset($row->crm_row_revision);$rows[$id]=$row;
                }
            }
            foreach($probes as $probe){$id=(int)$probe->id;$next[$id]=['revision'=>$probe->crm_row_revision,'row'=>(array)$rows[$id]];}
            // Bound cache size and lifetime. Permissions and filters are re-evaluated on every request.
            if(strlen(serialize($next))<=262144)try{$cache->put($key,$next,90);}catch(\Throwable $e){}
            return $page->setCollection($probes->map(fn($probe)=>$rows[(int)$probe->id]));
        }catch(\Throwable $e){
            // Unsupported SQL/cache configuration: no behavior change, no stale response.
            return $query->paginate(25);
        }
    }
}
