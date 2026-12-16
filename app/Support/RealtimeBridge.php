<?php

namespace App\Support;

use App\Events\RealtimeEvent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Turns database changes of the chat and interest tables into realtime events, without touching the controllers.
 * It listens to the Eloquent created, updated and deleted events and looks only at the table name.
 *
 * Channels:
 *   private user.{id}          new message in any of my chats, interest received or answered
 *   private conversation.{id}  message created, updated or deleted, read state, block
 *   presence online            who is online (set up in the provider)
 *
 * A failing broadcast (for example Reverb is not running) is logged and never breaks the API call.
 */
class RealtimeBridge
{
    public static function register(): void
    {
        foreach (['created', 'updated', 'deleted'] as $what) {
            Event::listen("eloquent.{$what}: *", function (string $event, array $data) use ($what) {
                $model = $data[0] ?? null;

                if (! $model instanceof Model || ! config('broadcasting.default')) {
                    return;
                }

                try {
                    self::handle($what, $model);
                } catch (\Throwable $e) {
                    Log::warning('realtime broadcast failed', ['error' => get_class($e)]);
                }
            });
        }
    }

    public static function inConversation(string $userId, string $conversationId): bool
    {
        if (! Str::isUuid($conversationId)) {
            return false;
        }

        return DB::table('conversation_participants')->where('conversation_id', $conversationId)->where('user_id', $userId)->exists()
            || DB::table('conversations')->where('id', $conversationId)->where('created_by', $userId)->exists();
    }

    private static function handle(string $what, Model $m): void
    {
        match ($m->getTable()) {
            'messages' => self::message($what, $m),
            'interests' => self::interest($what, $m),
            'message_read_states' => self::readState($what, $m),
            'user_blocks' => self::block($what, $m),
            default => null,
        };
    }

    private static function message(string $what, Model $m): void
    {
        $conv = (string) $m->conversation_id;

        if ($conv === '') {
            return;
        }

        $deleted = $what === 'deleted' || ($what === 'updated' && $m->deleted_at !== null);
        $name = $deleted ? 'message.deleted' : ($what === 'created' ? 'message.created' : 'message.updated');

        $row = [
            'id' => (string) $m->id,
            'conversation_id' => $conv,
            'sender_id' => (string) $m->sender_id,
            'created_at' => self::iso($m->created_at),
            'deleted_at' => $deleted ? (self::iso($m->deleted_at) ?? now()->toAtomString()) : null,
        ];

        if (! $deleted) {
            $row['body'] = (string) $m->body;
        }

        self::send("conversation.{$conv}", $name, $row);

        foreach (self::participants($conv) as $uid) {
            if ($uid !== (string) $m->sender_id) {
                self::send("user.{$uid}", $name, $row);
            }
        }
    }

    private static function interest(string $what, Model $m): void
    {
        $row = [
            'id' => (string) $m->id,
            'sender_id' => (string) $m->sender_id,
            'receiver_id' => (string) $m->receiver_id,
            'status' => $what === 'deleted' ? 'withdrawn' : (string) $m->status,
        ];

        if ($what === 'created') {
            self::send("user.{$row['receiver_id']}", 'interest.created', $row);
            return;
        }

        self::send("user.{$row['receiver_id']}", 'interest.updated', $row);
        self::send("user.{$row['sender_id']}", 'interest.updated', $row);
    }

    private static function readState(string $what, Model $m): void
    {
        if ($what === 'deleted' || (string) $m->conversation_id === '') {
            return;
        }

        self::send("conversation.{$m->conversation_id}", 'read.updated', [
            'conversation_id' => (string) $m->conversation_id,
            'user_id' => (string) $m->user_id,
            'last_read_message_id' => $m->last_read_message_id ? (string) $m->last_read_message_id : null,
            'last_read_at' => self::iso($m->last_read_at),
        ]);
    }

    private static function block(string $what, Model $m): void
    {
        if ((string) $m->conversation_id === '') {
            return;
        }

        self::send("conversation.{$m->conversation_id}", 'block.changed', [
            'conversation_id' => (string) $m->conversation_id,
            'blocker_id' => (string) $m->blocker_id,
            'blocked_id' => (string) $m->blocked_id,
            'active' => $what !== 'deleted',
        ]);
    }

    private static function send(string $channel, string $name, array $payload): void
    {
        event(new RealtimeEvent($channel, $name, $payload));
    }

    /** @return array<int, string> */
    private static function participants(string $conversationId): array
    {
        return DB::table('conversation_participants')
            ->where('conversation_id', $conversationId)
            ->pluck('user_id')
            ->map(fn ($v) => (string) $v)
            ->all();
    }

    private static function iso($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $value instanceof \DateTimeInterface ? $value->format(DATE_ATOM) : (string) $value;
    }
}
