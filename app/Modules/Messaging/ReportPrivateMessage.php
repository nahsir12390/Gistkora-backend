<?php

namespace App\Modules\Messaging;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class ReportPrivateMessage
{
    public function __construct(private ConversationAccess $access) {}

    public function submit(User $reporter, int $conversation, int $message, string $reason): void
    {
        DB::transaction(function () use ($reporter, $conversation, $message, $reason): void {
            abort_unless(User::query()->lockForUpdate()->findOrFail($reporter->id)->isActive(), 403);
            // Former recipients can flag retained incoming messages. Return the same acknowledgment for misses.
            if (! $this->access->owned($reporter->id)->where('conversations.id', $conversation)
                ->join('private_messages as message', 'message.conversation_id', '=', 'conversations.id')
                ->where('message.id', $message)->where('message.sender_id', '<>', $reporter->id)->exists()) {
                return;
            }
            DB::table('private_message_reports')->upsert([[
                'message_id' => $message, 'reporter_id' => $reporter->id, 'reason' => $reason,
                'created_at' => now(), 'updated_at' => now(),
            ]], ['message_id', 'reporter_id', 'reason'], ['reason']);
        }, attempts: 3);
    }
}
