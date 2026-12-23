<?php

namespace App\Http\Controllers;

use App\Events\ChatChanged;
use App\Models\Message;
use App\Models\User;
use App\Services\{ImageOptimizer,UploadGuard,ThreadIndex};
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ChatController
{
    private const PAGE = 40;
    private const SEARCH_SCAN = 400;
    private const RECEIPT_BATCH = 500;
    private const EMOJI = ['👍','❤️','😂','😮','😢','🙏','🔥','🎉'];
    private const IMAGES = ['image/jpeg','image/png','image/webp','image/gif'];
    private const FILE_TYPES = [
        'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'],
        'webp' => ['image/webp'], 'gif' => ['image/gif'], 'pdf' => ['application/pdf'],
        'doc' => ['application/msword'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'xls' => ['application/vnd.ms-excel'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'ppt' => ['application/vnd.ms-powerpoint'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation'],
        'txt' => ['text/plain'], 'csv' => ['text/plain','text/csv','application/csv'],
        'mp3' => ['audio/mpeg'], 'wav' => ['audio/wav','audio/x-wav','audio/vnd.wave'],
        'ogg' => ['audio/ogg','application/ogg'], 'm4a' => ['audio/mp4','audio/x-m4a','video/mp4'],
        'mp4' => ['video/mp4'], 'webm' => ['video/webm','audio/webm'],
    ];

    private function active(Request $request): User
    {
        $user = $request->user();
        abort_unless($user && $user->status === 'active', 403);
        return $user;
    }

    private function peer(Request $request, User $peer, bool $write=false): User
    {
        $user = $this->active($request);
        abort_unless($write ? $user->canChat($peer) : $user->canReadChat($peer), 403);
        return $user;
    }

    /** Serialize account status/department changes with chat mutations; never use cached permission checks. */
    private function lockedPeers(User $user,User $peer,string $permission,bool $write=true):array
    {
        $accounts=User::whereIn('id',[$user->id,$peer->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $sender=$accounts->get($user->id);$recipient=$accounts->get($peer->id);
        abort_unless($sender&&$recipient&&!$sender->deleted_at&&!$recipient->deleted_at,403);
        foreach([$sender,$recipient] as $account)request()->attributes->remove('crm.permissions.'.$account->id.'.'.$account->role);
        request()->attributes->remove('crm.communication.policy');
        abort_unless(($write?$sender->canChat($recipient):$sender->canReadChat($recipient))&&$sender->allowsWorkspace('messenger.access')&&$sender->allowsWorkspace($permission),403,'Messaging permission or account status changed.');
        return [$sender,$recipient];
    }

    /** A failed DB acknowledgement must never delete a file referenced by a committed message. */
    private function discardUnreferencedAttachment(?string $path):void
    {
        if(!$path)return;
        try{if(!Message::where('attachment_path',$path)->exists())Storage::disk('local')->delete($path);}catch(\Throwable $e){
            // Preserve private bytes if DB or storage is unavailable; do not risk a broken committed message.
            try{\Illuminate\Support\Facades\Log::warning('Unconfirmed chat upload retained for administrator review.');}catch(\Throwable $ignored){}
        }
    }

    private function signal(array $ids, string $kind = 'message'): void
    {
        \App\Services\RealtimeSignal::send($ids,$kind);
    }

    private function like(string $text): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text).'%';
    }

    /** Two index seeks instead of sorting a potentially enormous OR query. */
    private function ids(int $a, int $b, int $limit, ?int $before = null, ?int $after = null): array
    {
        $ascending = $after !== null;
        $ids = [];
        foreach ([[$a,$b],[$b,$a]] as [$sender,$recipient]) {
            $query = Message::query()->where('sender_id', $sender)->where('recipient_id', $recipient)
                ->when($before !== null, fn ($q) => $q->where('id', '<', $before))
                ->when($after !== null, fn ($q) => $q->where('id', '>', $after));
            $ids = array_merge($ids, $query->orderBy('id', $ascending ? 'asc' : 'desc')->limit($limit)->pluck('id')->map(fn ($id) => (int)$id)->all());
        }
        $ascending ? sort($ids, SORT_NUMERIC) : rsort($ids, SORT_NUMERIC);
        return array_slice($ids, 0, $limit);
    }

    private function latest(int $a, int $b): int
    {
        return $this->ids($a, $b, 1)[0] ?? 0;
    }

    private function name(?string $name): string
    {
        $clean = preg_replace('/[\x00-\x1F\x7F]/u', '', str_replace('\\', '/', $name ?? 'attachment'));
        $clean = basename($clean ?: 'attachment');
        return Str::limit($clean ?: 'attachment', 180, '');
    }

    private function belongs(Message $message, User $user, User $peer): bool
    {
        return ((int)$message->sender_id === (int)$user->id && (int)$message->recipient_id === (int)$peer->id)
            || ((int)$message->sender_id === (int)$peer->id && (int)$message->recipient_id === (int)$user->id);
    }

    /** Serialize only the bounded window and its reply/reaction references. */
    private function payload(Collection $messages, User $user, User $peer): array
    {
        if ($messages->isEmpty()) return [];
        $replies = Message::between($user->id,$peer->id)->whereIn('id', $messages->pluck('reply_id')->filter()->unique()->values())
            ->get(['id','sender_id','recipient_id','body','attachment_name','deleted_at'])
            ->filter(fn ($message) => $this->belongs($message,$user,$peer))->keyBy('id');
        $reactions = DB::table('message_reactions')->whereIn('message_id', $messages->pluck('id'))
            ->whereIn('user_id', [$user->id, $peer->id])->get()->groupBy('message_id');
        return $messages->map(function (Message $message) use ($replies, $reactions) {
            $deleted = $message->deleted_at !== null;
            $reply = $replies->get($message->reply_id);
            $data = [
                'id'=>(int)$message->id, 'sender_id'=>(int)$message->sender_id, 'recipient_id'=>(int)$message->recipient_id,
                'client_id'=>$message->client_id, 'body'=>$deleted ? null : $message->body,
                'attachment_name'=>!$deleted && $message->attachment_path ? $this->name($message->attachment_name) : null,
                'attachment_mime'=>$deleted ? null : $message->attachment_mime,
                'attachment_size'=>$deleted ? null : $message->attachment_size,
                'reply_id'=>$deleted ? null : $message->reply_id,
                'reply'=>$deleted || !$reply ? null : ['id'=>(int)$reply->id,'sender_id'=>(int)$reply->sender_id,
                    'text'=>$reply->deleted_at ? 'Message deleted' : Str::limit($reply->body ?? ($reply->attachment_name ?: 'Message'), 140)],
                'reactions'=>$deleted ? [] : $reactions->get($message->id, collect())->sortBy('user_id')->map(fn ($r) => ['user_id'=>(int)$r->user_id,'emoji'=>$r->emoji])->values()->all(),
                'created_at'=>$message->created_at?->toISOString(), 'edited_at'=>$deleted ? null : $message->edited_at?->toISOString(),
                'deleted_at'=>$message->deleted_at?->toISOString(), 'read_at'=>$message->read_at?->toISOString(), 'delivered_at'=>$message->delivered_at?->toISOString(),
            ];
            $data['version'] = hash('sha256', json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
            return $data;
        })->values()->all();
    }

    private function rows(User $user, User $peer, array $ids): array
    {
        if (!$ids) return [];
        $messages = Message::between($user->id,$peer->id)->whereIn('id', $ids)->orderBy('id')->get()->filter(fn ($message) => $this->belongs($message,$user,$peer));
        return $this->payload($messages, $user, $peer);
    }

    private function window(User $user, User $peer, ?int $before = null, ?int $after = null): array
    {
        $ids = $this->ids($user->id, $peer->id, self::PAGE + 1, $before, $after);
        $extra = count($ids) > self::PAGE;
        $ids = array_slice($ids, 0, self::PAGE);
        sort($ids, SORT_NUMERIC);
        $latest = $before===null&&$after===null ? ($ids ? end($ids) : 0) : $this->latest($user->id, $peer->id);
        return [
            'messages'=>$this->rows($user, $peer, $ids),
            'has_older'=>$after !== null ? (bool)($ids && $this->ids($user->id, $peer->id, 1, $ids[0])) : $extra,
            'has_newer'=>$ids ? $latest > end($ids) : $latest > 0,
            'latest_id'=>$latest,
            'typing'=>(bool)cache()->get('typing:'.$peer->id.':'.$user->id),
            'peer'=>['id'=>(int)$peer->id,'name'=>$peer->name,'role'=>$peer->role,'status'=>$peer->status,'can_send'=>$peer->status==='active'&&$peer->allowsWorkspace('messenger.access'),'last_seen_at'=>$peer->last_seen_at?->toISOString(),'profile_photo_url'=>$peer->profile_photo_url],
        ];
    }

    public function contacts(Request $request)
    {
        $user = $this->active($request);
        $d = $request->validate(['q'=>'nullable|string|max:100','page'=>'nullable|integer|min:1|max:100000','cursor_mode'=>'nullable|boolean','unread_only'=>'nullable|boolean','cursor'=>'nullable|string|max:1000']);
        $base = User::query()->select('id','name','role','status','department','designation','last_seen_at','profile_photo_path')
            ->where('id','!=',$user->id)->whereIn('role',\App\Services\CommunicationPolicy::peers($user->role))
            ->where(fn($q)=>$q->where('status','active')->orWhere(fn($b)=>$b->whereIn('status',['inactive','suspended'])->where(fn($c)=>$c->whereExists(Message::selectRaw('1')->where('sender_id',$user->id)->whereColumn('recipient_id','users.id'))->orWhereExists(Message::selectRaw('1')->where('recipient_id',$user->id)->whereColumn('sender_id','users.id')))))
            ->when(!empty($d['q']), fn ($q) => $q->whereRaw("name LIKE ? ESCAPE '!'", [$this->like($d['q'])]));
        if ($request->boolean('unread_only')) {
            $base->where('users.status','active')->whereNull('users.deleted_at')
                ->whereExists(Message::selectRaw('1')->whereColumn('sender_id','users.id')->where('recipient_id',$user->id)->whereNull('read_at')->whereNull('deleted_at'));
        }
        if (config('crm.thread_index')) {
            $base->addSelect(['latest_indexed'=>DB::table('crm_thread_index')->select('last_message_id')->where('owner_id',$user->id)->whereColumn('peer_id','users.id')->limit(1)]);
            $sorted=DB::query()->fromSub($base,'eligible')->select('eligible.*')->selectRaw('COALESCE(latest_indexed,0) AS latest');
        } else {
            $base->addSelect([
                'latest_sent'=>Message::select('id')->where('sender_id',$user->id)->whereColumn('recipient_id','users.id')->orderByDesc('id')->limit(1),
                'latest_received'=>Message::select('id')->whereColumn('sender_id','users.id')->where('recipient_id',$user->id)->orderByDesc('id')->limit(1),
            ]);
            $sorted=DB::query()->fromSub($base,'eligible')->select('eligible.*')
                ->selectRaw('CASE WHEN COALESCE(latest_sent,0) > COALESCE(latest_received,0) THEN COALESCE(latest_sent,0) ELSE COALESCE(latest_received,0) END AS latest');
        }
        $ordered=DB::query()->fromSub($sorted,'contact_page')->select('contact_page.*')->orderByDesc('latest')->orderBy('name')->orderBy('id');
        $page=$request->boolean('cursor_mode')?$ordered->cursorPaginate(30):$ordered->paginate(30);
        $last = Message::whereIn('id', $page->getCollection()->pluck('latest')->filter())
            ->get(['id','sender_id','recipient_id','body','attachment_name','deleted_at','created_at'])->keyBy('id');
        // One bounded query for the whole page instead of 30 separate round trips.
        $counts = DB::query()->selectRaw('1 AS ready');
        foreach ($page->getCollection() as $contact) {
            if($contact->status!=='active')continue;
            $capped=Message::where('sender_id',(int)$contact->id)->where('recipient_id',$user->id)
                ->whereNull('read_at')->whereNull('deleted_at')->orderBy('id')->limit(100)->select('id');
            $counts->selectSub(DB::query()->fromSub($capped,'capped')->selectRaw('COUNT(*)'),'u_'.(int)$contact->id);
        }
        $unread=(array)$counts->first();
        $page->through(function ($contact) use ($user,$last,$unread) {
            $contact->profile_photo_url = User::profilePhotoUrlFor((int)$contact->id, $contact->profile_photo_path);
            unset($contact->profile_photo_path);
            // A 99+ badge avoids counting millions of unread rows for a contact.
            $contact->unread = $contact->status==='active'?(int)($unread['u_'.(int)$contact->id]??0):0;
            $message = $last->get($contact->latest);
            // Never serialize a message selected by a damaged derived index if it is from another pair.
            if ($message && !(((int)$message->sender_id===(int)$user->id && (int)$message->recipient_id===(int)$contact->id)||((int)$message->recipient_id===(int)$user->id && (int)$message->sender_id===(int)$contact->id))) $message=null;
            $contact->preview = $message ? ($message->deleted_at ? 'Message deleted' : Str::limit($message->body ?? ($message->attachment_name ?: 'Attachment'), 70)) : null;
            $contact->last_message_at = $message?->created_at?->toISOString();
            $contact->last_seen_at = $contact->last_seen_at ? \Illuminate\Support\Carbon::parse($contact->last_seen_at)->toISOString() : null;
            return $contact;
        });
        return $page;
    }

    public function history(Request $request, User $p)
    {
        $user = $this->peer($request, $p);
        $d = $request->validate(['before'=>'nullable|integer|min:1','after'=>'nullable|integer|min:1|prohibits:before']);
        return $this->window($user, $p, isset($d['before']) ? (int)$d['before'] : null, isset($d['after']) ? (int)$d['after'] : null);
    }

    // Preserve the original array endpoint for existing clients; the new UI uses /history.
    public function messages(Request $request, User $p)
    {
        $user = $this->peer($request, $p);
        $d = $request->validate(['before'=>'nullable|integer|min:1','after'=>'nullable|integer|min:1|prohibits:before','q'=>'nullable|string|max:120']);
        if (isset($d['q']) && $d['q'] !== '') {abort_unless($user->allowsWorkspace('chat.search'),403,'Message search permission required.');return $this->searchWindow($user, $p, $d['q'], isset($d['before']) ? (int)$d['before'] : null)['messages'];}
        return $this->rows($user, $p, $this->ids($user->id,$p->id,isset($d['after']) ? 100 : 50,isset($d['before']) ? (int)$d['before'] : null,isset($d['after']) ? (int)$d['after'] : null));
    }

    public function sync(Request $request, User $p)
    {
        $user = $this->peer($request, $p);
        $d = $request->validate(['live'=>'required|boolean','known'=>'present|array|max:40','known.*.id'=>'required|integer|min:1|distinct','known.*.version'=>'required|string|size:64']);
        $known = collect($d['known'])->pluck('version','id');
        if ($d['live']) {
            $result = $this->window($user, $p);
        } else {
            $ids = collect($d['known'])->pluck('id')->map(fn ($v) => (int)$v)->all();
            $result = ['messages'=>$this->rows($user,$p,$ids),'latest_id'=>$this->latest($user->id,$p->id),
                'typing'=>(bool)cache()->get('typing:'.$p->id.':'.$user->id),
                'peer'=>['id'=>(int)$p->id,'name'=>$p->name,'role'=>$p->role,'status'=>$p->status,'can_send'=>$p->status==='active'&&$p->allowsWorkspace('messenger.access'),'last_seen_at'=>$p->last_seen_at?->toISOString(),'profile_photo_url'=>$p->profile_photo_url]];
        }
        $result['ids'] = array_column($result['messages'], 'id');
        $result['messages'] = array_values(array_filter($result['messages'], fn ($m) => $known->get($m['id']) !== $m['version']));
        return $result;
    }

    private function searchWindow(User $user, User $peer, string $text, ?int $before): array
    {
        // Search older windows on demand, including the case of zero matches in this window.
        $ids = $this->ids($user->id, $peer->id, self::SEARCH_SCAN + 1, $before);
        $more = count($ids) > self::SEARCH_SCAN;
        $ids = array_slice($ids, 0, self::SEARCH_SCAN);
        $matching = Message::whereIn('id',$ids)->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereRaw("body LIKE ? ESCAPE '!'",[$this->like($text)])->orWhereRaw("attachment_name LIKE ? ESCAPE '!'",[$this->like($text)]))
            ->orderByDesc('id')->limit(self::PAGE+1)->pluck('id')->map(fn ($v)=>(int)$v)->all();
        $extra = count($matching) > self::PAGE;
        $matching = array_slice($matching,0,self::PAGE);
        $next = $extra ? end($matching) : ($more ? end($ids) : null);
        return ['messages'=>$this->rows($user,$peer,$matching),'next_before'=>$next ?: null,'scanned'=>count($ids)];
    }

    public function search(Request $request, User $p)
    {
        $user = $this->peer($request, $p);
        $d = $request->validate(['q'=>'required|string|min:1|max:120','before'=>'nullable|integer|min:1','mode'=>'nullable|in:literal,words']);
        if (($d['mode']??'literal')==='words') {
            abort_unless(\App\Services\SearchIndex::available(),422,'Indexed word search is not configured. Use literal search.');
            $q=Message::between($user->id,$p->id)->whereNull('deleted_at')->whereFullText(['body','attachment_name'],$d['q'])
                ->when(isset($d['before']),fn($q)=>$q->where('id','<',(int)$d['before']));
            $ids=$q->orderByDesc('id')->limit(self::PAGE+1)->pluck('id')->map(fn($v)=>(int)$v)->all();
            $more=count($ids)>self::PAGE;$ids=array_slice($ids,0,self::PAGE);
            return ['messages'=>$this->rows($user,$p,$ids),'next_before'=>$more?end($ids):null,'scanned'=>null,'mode'=>'words'];
        }
        return $this->searchWindow($user,$p,$d['q'],isset($d['before']) ? (int)$d['before'] : null);
    }

    public function media(Request $request, User $p)
    {
        $user=$this->peer($request,$p);$d=$request->validate(['before'=>'nullable|integer|min:1']);
        $matches=[];
        foreach([[$user->id,$p->id],[$p->id,$user->id]] as [$sender,$recipient]){
            $query=Message::where('sender_id',$sender)->where('recipient_id',$recipient)->whereNull('deleted_at')->whereNotNull('attachment_path')
                ->when(isset($d['before']),fn($q)=>$q->where('id','<',(int)$d['before']));
            $matches=array_merge($matches,$query->orderByDesc('id')->limit(self::PAGE+1)->pluck('id')->map(fn($v)=>(int)$v)->all());
        }
        rsort($matches,SORT_NUMERIC);$extra=count($matches)>self::PAGE;$matches=array_slice($matches,0,self::PAGE);
        return ['messages'=>$this->rows($user,$p,$matches),'next_before'=>$extra?end($matches):null,'scanned'=>null];
    }

    public function send(Request $request, User $p)
    {
        $user = $this->peer($request, $p, true);
        abort_unless($p->allowsWorkspace('messenger.access'),403,'The recipient cannot receive messages.');
        $d = $request->validate([
            'client_id'=>'required|uuid','body'=>'nullable|string|max:10000|required_without:attachment',
            'attachment'=>'nullable|file|max:2048|required_without:body','reply_id'=>'nullable|integer|min:1',
        ]);
        if($request->hasFile('attachment'))abort_unless($user->allowsWorkspace('chat.upload'),403,'Attachment upload permission required.');
        $existing = Message::where('sender_id',$user->id)->where('client_id',$d['client_id'])->first();
        if ($existing) {
            abort_unless((int)$existing->recipient_id === (int)$p->id,409);
            return $this->payload(collect([$existing]),$user,$p)[0];
        }
        if (!empty($d['reply_id'])) abort_unless(Message::between($user->id,$p->id)->whereKey($d['reply_id'])->whereNull('deleted_at')->exists(),422,'Invalid reply.');
        $file = $request->file('attachment');
        $path = $mime = $name = $size = null;
        if ($file) {
            $mime = $file->getMimeType();
            $ext = strtolower($file->getClientOriginalExtension());
            if (!isset(self::FILE_TYPES[$ext]) || !in_array($mime,self::FILE_TYPES[$ext],true)) {
                throw ValidationException::withMessages(['attachment'=>'Unsupported or mismatched file type. Use a supported image, document, audio or video file.']);
            }
            if (in_array($mime,self::IMAGES,true)) {
                $dimensions = @getimagesize($file->getPathname());
                if (!$dimensions || $dimensions[0] > 6000 || $dimensions[1] > 6000 || $dimensions[0] * $dimensions[1] > 24000000) {
                    throw ValidationException::withMessages(['attachment'=>'Image dimensions are too large or the image is invalid.']);
                }
            }
            $name = $this->name($file->getClientOriginalName());
            $size = $file->getSize();
            if (!$size) throw ValidationException::withMessages(['attachment'=>'The file is empty.']);
            $normalized = UploadGuard::prepareChatAttachment($file, $mime);
            // Never store unscanned originals when the raster normalization path is used.
            if ($normalized !== null) {
                $path = 'chat/'.Str::uuid().'.'.$ext;
                $size = strlen($normalized);
                try {
                    abort_unless(Storage::disk('local')->put($path,$normalized,['visibility'=>'private']),503,'Attachment storage is unavailable. Please retry.');
                } catch (\Throwable $e) {
                    try { Storage::disk('local')->delete($path); } catch (\Throwable $ignored) {}
                    throw $e;
                }
            } else {
                // Random private storage path; original is accepted only by the configured scanner policy.
                $path = $file->storeAs('chat', Str::uuid().'.'.$ext, 'local');
                abort_unless(is_string($path) && $path !== '',503,'Attachment storage is unavailable. Please retry.');
            }
        }
        try {
            $message = DB::transaction(function()use($user,$p,$d,$path,$name,$mime,$size){
                [$sender,$recipient]=$this->lockedPeers($user,$p,'chat.send');
                abort_unless($recipient->allowsWorkspace('messenger.access'),403,'Recipient permission changed.');
                if($path)abort_unless($sender->allowsWorkspace('chat.upload'),403);
                $existing=Message::where('sender_id',$sender->id)->where('client_id',$d['client_id'])->first();
                if($existing){abort_unless((int)$existing->recipient_id===(int)$recipient->id,409);return $existing;}
                if(!empty($d['reply_id']))abort_unless(Message::between($sender->id,$recipient->id)->whereKey($d['reply_id'])->whereNull('deleted_at')->lockForUpdate()->first(),422,'Invalid reply.');
                $message=Message::create(['sender_id'=>$user->id,'recipient_id'=>$p->id,'client_id'=>$d['client_id'],
                    'body'=>$d['body']??null,'attachment_path'=>$path,'attachment_name'=>$name,'attachment_mime'=>$mime,
                    'attachment_size'=>$size,'reply_id'=>$d['reply_id']??null]);
                if(in_array(DB::getDriverName(),['mysql','sqlite'],true))ThreadIndex::upsert([$message]);return $message;
            },3);
        } catch (\Throwable $e) {
            $this->discardUnreferencedAttachment($path);
            if($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface)throw $e;
            $existing = Message::where('sender_id',$user->id)->where('client_id',$d['client_id'])->first();
            if ($existing) {
                abort_unless((int)$existing->recipient_id === (int)$p->id,409);
                return $this->payload(collect([$existing]),$user,$p)[0];
            }
            throw $e;
        }
        if(!$message->wasRecentlyCreated){
            if($path!==$message->attachment_path)$this->discardUnreferencedAttachment($path);
            return response()->json($this->payload(collect([$message]),$user,$p)[0]);
        }
        $this->signal([$user->id,$p->id]);
        return response()->json($this->payload(collect([$message]),$user,$p)[0],201);
    }

    private function ownMessage(User $user, User $peer, Message $message): Message
    {
        abort_unless((int)$message->sender_id === (int)$user->id && (int)$message->recipient_id === (int)$peer->id,403);
        return $message;
    }

    public function edit(Request $request, User $p, Message $m)
    {
        $user = $this->peer($request,$p,true);
        $this->ownMessage($user,$p,$m);
        $d = $request->validate(['body'=>'required|string|max:10000']);
        DB::transaction(function () use ($m,$d,$user,$p) {
            [$sender,$recipient]=$this->lockedPeers($user,$p,'chat.edit');
            $current = $this->ownMessage($sender,$recipient,Message::lockForUpdate()->findOrFail($m->id));
            abort_if($current->deleted_at || $current->body === null || $current->body === '',409,'This message cannot be edited.');
            $current->update(['body'=>$d['body'],'edited_at'=>now()]);
        },3);
        $this->signal([$user->id,$p->id]);
        return $this->payload(collect([$m->fresh()]),$user,$p)[0];
    }

    public function remove(Request $request, User $p, Message $m)
    {
        $user = $this->peer($request,$p,true);
        $this->ownMessage($user,$p,$m);
        // Redact for both participants; keep the original row and attachment on disk.
        DB::transaction(function()use($user,$p,$m){[$sender,$recipient]=$this->lockedPeers($user,$p,'chat.delete');$current=$this->ownMessage($sender,$recipient,Message::lockForUpdate()->findOrFail($m->id));if(!$current->deleted_at)$current->update(['deleted_at'=>now()]);},3);
        $this->signal([$user->id,$p->id]);
        return $this->payload(collect([$m->fresh()]),$user,$p)[0];
    }

    public function reaction(Request $request, User $p, Message $m)
    {
        $user = $this->peer($request,$p,true);
        abort_unless(Message::between($user->id,$p->id)->whereKey($m->id)->exists(),403);
        $d = $request->validate(['emoji'=>['present','nullable',\Illuminate\Validation\Rule::in(self::EMOJI)]]);
        DB::transaction(function () use ($user,$p,$m,$d) {
            [$sender,$recipient]=$this->lockedPeers($user,$p,'chat.react');
            $current = Message::between($sender->id,$recipient->id)->lockForUpdate()->findOrFail($m->id);
            abort_if($current->deleted_at,409,'Message deleted.');
            if ($d['emoji'] === null) DB::table('message_reactions')->where('message_id',$m->id)->where('user_id',$user->id)->delete();
            else DB::table('message_reactions')->upsert([['message_id'=>$m->id,'user_id'=>$user->id,'emoji'=>$d['emoji']]],['message_id','user_id'],['emoji']);
        },3);
        $this->signal([$user->id,$p->id]);
        return $this->payload(collect([$m->fresh()]),$user,$p)[0];
    }

    public function receipt(Request $request, User $p)
    {
        $user = $this->peer($request,$p);
        $d = $request->validate(['through'=>'required|integer|min:1']);
        $ids = Message::where('sender_id',$p->id)->where('recipient_id',$user->id)->whereNull('read_at')
            ->where('id','<=',$d['through'])->orderBy('id')->limit(self::RECEIPT_BATCH)->pluck('id');
        if ($ids->isNotEmpty()) {
            $changed = Message::whereIn('id',$ids)->whereNull('read_at')->update(['read_at'=>now(),'delivered_at'=>DB::raw('COALESCE(delivered_at,CURRENT_TIMESTAMP)')]);
            if ($changed) $this->signal([$p->id]);
        }
        return ['ok'=>true,'more'=>$ids->count() === self::RECEIPT_BATCH];
    }

    public function heartbeat(Request $request)
    {
        $user = $this->active($request);
        // Avoid write amplification when multiple tabs send a heartbeat.
        // The authenticated user already includes last_seen_at. Skip redundant UPDATEs without a cache query.
        if(!$user->last_seen_at||$user->last_seen_at<now()->subSeconds(20))User::whereKey($user->id)->where('status','active')->where(fn($q)=>$q->whereNull('last_seen_at')->orWhere('last_seen_at','<',now()->subSeconds(20)))->update(['last_seen_at'=>now()]);
        if(!$user->allowsWorkspace('messenger.access'))return ['ok'=>true];
        $ids = Message::where('recipient_id',$user->id)->whereNull('delivered_at')->orderBy('id')->limit(self::RECEIPT_BATCH)->pluck('id');
        if ($ids->isNotEmpty()) Message::whereIn('id',$ids)->whereNull('delivered_at')->update(['delivered_at'=>now()]);
        return ['ok'=>true];
    }

    public function typing(Request $request, User $p)
    {
        $user = $this->peer($request,$p,true);
        abort_unless($p->allowsWorkspace('messenger.access'),403);
        $d = $request->validate(['typing'=>'sometimes|boolean']);
        $key = 'typing:'.$user->id.':'.$p->id;
        if (($d['typing']??true) === false) {
            if (cache()->forget($key)) $this->signal([$p->id],'typing');
        } else {
            $started = cache()->add($key,true,6);
            if (!$started) cache()->put($key,true,6);
            else $this->signal([$p->id],'typing');
        }
        // Signal transitions only, not every keystroke.
        return ['ok'=>true];
    }

    public function typingStatus(Request $request, User $p)
    {
        $user = $this->peer($request,$p);
        return ['typing'=>(bool)cache()->get('typing:'.$p->id.':'.$user->id)];
    }

    public function attachment(Request $request, Message $m)
    {
        $user = $this->active($request);
        abort_unless(in_array((int)$user->id,[(int)$m->sender_id,(int)$m->recipient_id],true),403);
        $other = User::findOrFail((int)$user->id === (int)$m->sender_id ? $m->recipient_id : $m->sender_id);
        abort_unless($user->canReadChat($other),403);
        $disk = Storage::disk('local');
        abort_unless(!$m->deleted_at && $m->attachment_path && $disk->exists($m->attachment_path),404);
        $headers = ['X-Content-Type-Options'=>'nosniff','Cache-Control'=>'private, no-store','Content-Security-Policy'=>"default-src 'none'; sandbox",'Cross-Origin-Resource-Policy'=>'same-origin'];
        if ($request->boolean('preview') && in_array($m->attachment_mime,self::IMAGES,true) && $disk->mimeType($m->attachment_path) === $m->attachment_mime) {
            if ($request->boolean('thumbnail') && ($thumb=ImageOptimizer::thumbnail($m->attachment_path))) return $disk->response($thumb,'preview.jpg',$headers+['Content-Type'=>'image/jpeg'],'inline');
            return $disk->response($m->attachment_path,$this->name($m->attachment_name),$headers+['Content-Type'=>$m->attachment_mime],'inline');
        }
        return $disk->download($m->attachment_path,$this->name($m->attachment_name),$headers+['Content-Type'=>'application/octet-stream']);
    }
}
