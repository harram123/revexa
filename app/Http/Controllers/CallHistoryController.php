<?php

namespace App\Http\Controllers;

use App\Models\CrmCall;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Read-only call metadata. Never select SDP, device hashes or media. */
class CallHistoryController
{
    private const PAGE_SIZE = 30;
    private const FIELDS = ['id','caller_id','callee_id','kind','state','created_at','accepted_at','ended_at','connected_at','connection_tracking'];

    public function index(Request $request)
    {
        $user = $request->user();
        $v = $request->validate([
            'scope' => 'sometimes|in:mine,all',
            'kind' => 'sometimes|in:voice,video',
            'state' => 'sometimes|in:ringing,accepted,ended,declined,missed,expired,cancelled,failed',
            'direction' => 'sometimes|in:incoming,outgoing',
            'from' => 'sometimes|date_format:Y-m-d\TH:i:s\Z',
            'until' => 'sometimes|date_format:Y-m-d\TH:i:s\Z',
            'before' => 'sometimes|uuid',
        ]);
        $all = ($v['scope'] ?? 'mine') === 'all';
        abort_if($all && $user->role !== 'admin', 403, 'Only administrators can view company-wide call history.');
        abort_if($all && isset($v['direction']), 422, 'Direction is available in your own call history only.');
        abort_if(isset($v['from'], $v['until']) && strcmp($v['from'], $v['until']) >= 0, 422, 'The end date must be after the start date.');

        $base = CrmCall::query();
        // Scope the cursor lookup too. A foreign call ID cannot reveal its date.
        if (!$all) $base->forUser($user->id);
        $cursor = null;
        if (isset($v['before'])) {
            $cursor = (clone $base)->whereKey($v['before'])->first(['id','created_at']);
            abort_unless($cursor && $cursor->created_at, 422, 'History page is no longer available. Refresh to start again.');
        }
        // Each personal direction uses its own index and retrieves at most 31 rows.
        // No offset scans, COUNT(*), SDP decryption or per-row user queries.
        $filtered = function (Builder $query) use ($v, $cursor): Builder {
            $query->whereNotNull('created_at');
            if (isset($v['kind'])) $query->where('kind', $v['kind']);
            if (isset($v['state'])) {
                if ($v['state'] === 'cancelled') $query->where('state', 'ended')->whereNull('accepted_at');
                elseif ($v['state'] === 'ended') $query->where('state', 'ended')->whereNotNull('accepted_at');
                else $query->where('state', $v['state']);
            }
            $zone = config('app.timezone', 'UTC');
            if (isset($v['from'])) $query->where('created_at','>=',CarbonImmutable::parse($v['from'],'UTC')->setTimezone($zone));
            if (isset($v['until'])) $query->where('created_at','<',CarbonImmutable::parse($v['until'],'UTC')->setTimezone($zone));
            if ($cursor) $query->where(fn($q) => $q->where('created_at','<',$cursor->getRawOriginal('created_at'))
                ->orWhere(fn($tie) => $tie->where('created_at',$cursor->getRawOriginal('created_at'))->where('id','<',$cursor->id)));
            return $query->orderByDesc('created_at')->orderByDesc('id')->limit(self::PAGE_SIZE + 1);
        };
        if ($all) {
            $rows = $filtered(CrmCall::query())->get(self::FIELDS);
        } else {
            $rows = collect();
            $direction = $v['direction'] ?? null;
            if ($direction !== 'incoming') $rows = $rows->concat($filtered(CrmCall::where('caller_id',$user->id))->get(self::FIELDS));
            if ($direction !== 'outgoing') $rows = $rows->concat($filtered(CrmCall::where('callee_id',$user->id))->get(self::FIELDS));
            $caseInsensitiveIds = in_array(DB::getDriverName(), ['mysql','mariadb'], true);
            $rows = $rows->unique('id')->sort(function ($a,$b) use ($caseInsensitiveIds) {
                return strcmp((string)$b->getRawOriginal('created_at'),(string)$a->getRawOriginal('created_at'))
                    ?: ($caseInsensitiveIds ? strcasecmp($b->id,$a->id) : strcmp($b->id,$a->id));
            })->values();
        }
        $more = $rows->count() > self::PAGE_SIZE;
        $rows = $rows->take(self::PAGE_SIZE)->values();
        $ids = $rows->flatMap(fn($c) => [$c->caller_id,$c->callee_id])->unique()->values();
        $people = User::whereIn('id',$ids)->get(['id','name','role','status','profile_photo_path'])->keyBy('id');
        $person = fn($p) => $p ? ['id'=>$p->id,'name'=>$p->name,'profile_photo_url'=>$p->profile_photo_url] : null;
        $data = $rows->map(function (CrmCall $c) use ($user,$all,$people,$person) {
            $caller = $people->get($c->caller_id);
            $callee = $people->get($c->callee_id);
            $direction = $c->caller_id === $user->id ? 'outgoing' : ($c->callee_id === $user->id ? 'incoming' : null);
            $peer = $direction === 'outgoing' ? $callee : ($direction === 'incoming' ? $caller : null);
            $state = $c->state === 'ended' && !$c->accepted_at ? 'cancelled' : $c->state;
            $start=$c->connection_tracking?$c->connected_at:$c->accepted_at;
            $duration=$start&&$c->ended_at?max(0,$c->ended_at->getTimestamp()-$start->getTimestamp()):null;
            return [
                'id'=>$c->id,'kind'=>$c->kind,'state'=>$state,'direction'=>$direction,
                'caller'=>$person($caller),'callee'=>$person($callee),'peer'=>$person($peer),
                'created_at'=>$c->created_at?->toISOString(),'accepted_at'=>$c->accepted_at?->toISOString(),'ended_at'=>$c->ended_at?->toISOString(),
                'duration_seconds'=>$duration,'connected_at'=>$c->connected_at?->toISOString(),'duration_basis'=>$c->connection_tracking?'connection':'acceptance',
                'can_call_back'=>!$all && $peer && $user->canChat($peer) && $user->allowsWorkspace('calls.'.$c->kind) && !in_array($c->state,['ringing','accepted'],true),
            ];
        })->all();
        return response()->json(['data'=>$data,'next_cursor'=>$more ? $rows->last()->id : null,'scope'=>$all?'all':'mine'])
            ->header('Cache-Control','private, no-store');
    }
}
