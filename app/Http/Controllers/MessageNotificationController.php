<?php

namespace App\Http\Controllers;

use App\Models\Message;
use App\Services\CommunicationPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class MessageNotificationController
{
    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless($user && $user->status === 'active' && $user->allowsWorkspace('messenger.access'), 403);
        $data = $request->validate(['after' => 'sometimes|required|integer|min:0']);
        $incoming = Message::query()->where('recipient_id', $user->id);
        $badge = \App\Services\UnreadMessages::count($user);

        // First visit is a baseline, not a notification for old/seeded messages.
        if (!array_key_exists('after', $data)) {
            return ['cursor' => (string) ((clone $incoming)->orderByDesc('id')->value('id') ?? 0),
                'messages' => [], 'more' => false, 'unread' => $badge];
        }

        $after = (int) $data['after'];
        // A bounded newest-first query; aggregate large bursts into one alert.
        // Advance across hidden/deleted rows as well, without revealing their details.
        $latest = (clone $incoming)->where('id', '>', $after)->orderByDesc('id')->value('id');
        if ($latest === null) return ['cursor' => (string) $after, 'messages' => [], 'more' => false, 'unread' => $badge];
        $rows = DB::table('messages')->join('users as sender', 'sender.id', '=', 'messages.sender_id')
            ->where('messages.recipient_id', $user->id)->where('messages.id', '>', $after)
            ->where('messages.id', '<=', $latest)->whereNull('messages.deleted_at')
            ->where('sender.status', 'active')->whereNull('sender.deleted_at')
            ->whereIn('sender.role', CommunicationPolicy::peers($user->role))
            ->where('messages.sender_id', '!=', $user->id)
            ->orderByDesc('messages.id')->limit(21)->get(['messages.id', 'sender.name as sender_name']);
        return ['cursor' => (string) $latest,
            'messages' => $rows->take(20)->map(fn ($row) => ['id' => (string) $row->id, 'sender_name' => $row->sender_name])->values(),
            'more' => $rows->count() > 20, 'unread' => $badge];
    }
}
