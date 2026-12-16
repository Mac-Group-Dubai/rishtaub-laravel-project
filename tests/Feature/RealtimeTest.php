<?php

namespace Tests\Feature;

use App\Events\RealtimeEvent;
use App\Models\Profile;
use App\Models\User;
use App\Support\RealtimeBridge;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\ApiTestCase;

class RealtimeFakeRow extends Model
{
    public $incrementing = false;
    protected $guarded = [];
}

/**
 * The bridge is tested with plain rows that carry the table name, so no model class names are assumed.
 * Whether the real controllers fire these events is checked by hand (see docs/REALTIME.md).
 */
class RealtimeTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['broadcasting.default' => 'null']);
    }

    private function member(): User
    {
        $user = User::factory()->create();

        $row = new Profile();
        $row->id = $user->id;
        $row->email = $user->email;
        foreach (['first_name' => 'Test', 'last_name' => 'User', 'gender' => 'male', 'dob' => '1995-01-01'] as $k => $v) {
            $row->{$k} = $v;
        }
        $row->save();

        return $user;
    }

    /** @return array{0: User, 1: User, 2: string} */
    private function pair(): array
    {
        $a = $this->member();
        $b = $this->member();
        $conv = (string) Str::uuid();

        DB::table('conversations')->insert(['id' => $conv, 'created_by' => $a->id, 'created_at' => now(), 'updated_at' => now(), 'last_message_at' => now()]);
        DB::table('conversation_participants')->insert([
            ['conversation_id' => $conv, 'user_id' => $a->id, 'joined_at' => now()],
            ['conversation_id' => $conv, 'user_id' => $b->id, 'joined_at' => now()],
        ]);

        return [$a, $b, $conv];
    }

    private function fire(string $what, string $table, array $attrs): void
    {
        $m = new RealtimeFakeRow();
        $m->setTable($table);
        $m->setRawAttributes($attrs, true);

        event("eloquent.{$what}: " . RealtimeFakeRow::class, [$m]);
    }

    private function sent(string $channel, string $name): \Closure
    {
        return fn (RealtimeEvent $e) => $e->channel === $channel && $e->name === $name;
    }

    public function test_a_new_message_goes_to_the_chat_and_to_the_other_member_only(): void
    {
        Event::fake([RealtimeEvent::class]);
        [$a, $b, $conv] = $this->pair();

        $this->fire('created', 'messages', [
            'id' => (string) Str::uuid(), 'conversation_id' => $conv, 'sender_id' => $a->id,
            'body' => 'salam', 'created_at' => '2026-12-16 10:00:00',
        ]);

        Event::assertDispatched(RealtimeEvent::class, fn (RealtimeEvent $e) => $e->channel === "conversation.{$conv}"
            && $e->name === 'message.created' && $e->payload['body'] === 'salam' && $e->payload['sender_id'] === $a->id);
        Event::assertDispatched(RealtimeEvent::class, $this->sent("user.{$b->id}", 'message.created'));
        Event::assertNotDispatched(RealtimeEvent::class, fn (RealtimeEvent $e) => $e->channel === "user.{$a->id}");
    }

    public function test_a_removed_message_is_announced_without_its_text(): void
    {
        Event::fake([RealtimeEvent::class]);
        [$a, $b, $conv] = $this->pair();

        $this->fire('updated', 'messages', [
            'id' => (string) Str::uuid(), 'conversation_id' => $conv, 'sender_id' => $a->id,
            'body' => 'secret', 'created_at' => '2026-12-16 10:00:00', 'deleted_at' => '2026-12-16 11:00:00',
        ]);

        Event::assertDispatched(RealtimeEvent::class, fn (RealtimeEvent $e) => $e->channel === "conversation.{$conv}"
            && $e->name === 'message.deleted' && ! array_key_exists('body', $e->payload) && $e->payload['deleted_at'] !== null);
        Event::assertDispatched(RealtimeEvent::class, $this->sent("user.{$b->id}", 'message.deleted'));
    }

    public function test_interests_reach_the_right_members(): void
    {
        Event::fake([RealtimeEvent::class]);
        $a = $this->member();
        $b = $this->member();
        $row = ['id' => (string) Str::uuid(), 'sender_id' => $a->id, 'receiver_id' => $b->id, 'status' => 'pending'];

        $this->fire('created', 'interests', $row);
        Event::assertDispatched(RealtimeEvent::class, $this->sent("user.{$b->id}", 'interest.created'));
        Event::assertNotDispatched(RealtimeEvent::class, $this->sent("user.{$a->id}", 'interest.created'));

        $this->fire('updated', 'interests', array_merge($row, ['status' => 'accepted']));
        Event::assertDispatched(RealtimeEvent::class, fn (RealtimeEvent $e) => $e->channel === "user.{$a->id}"
            && $e->name === 'interest.updated' && $e->payload['status'] === 'accepted');
        Event::assertDispatched(RealtimeEvent::class, $this->sent("user.{$b->id}", 'interest.updated'));

        $this->fire('deleted', 'interests', $row);
        Event::assertDispatched(RealtimeEvent::class, fn (RealtimeEvent $e) => $e->name === 'interest.updated' && $e->payload['status'] === 'withdrawn');
    }

    public function test_read_state_and_block_changes_reach_the_chat(): void
    {
        Event::fake([RealtimeEvent::class]);
        [$a, $b, $conv] = $this->pair();

        $this->fire('updated', 'message_read_states', ['conversation_id' => $conv, 'user_id' => $b->id, 'last_read_message_id' => null, 'last_read_at' => '2026-12-16 10:00:00']);
        Event::assertDispatched(RealtimeEvent::class, $this->sent("conversation.{$conv}", 'read.updated'));

        $block = ['id' => (string) Str::uuid(), 'blocker_id' => $a->id, 'blocked_id' => $b->id, 'conversation_id' => $conv];
        $this->fire('created', 'user_blocks', $block);
        Event::assertDispatched(RealtimeEvent::class, fn (RealtimeEvent $e) => $e->name === 'block.changed' && $e->payload['active'] === true);

        $this->fire('deleted', 'user_blocks', $block);
        Event::assertDispatched(RealtimeEvent::class, fn (RealtimeEvent $e) => $e->name === 'block.changed' && $e->payload['active'] === false);
    }

    public function test_other_tables_are_ignored(): void
    {
        Event::fake([RealtimeEvent::class]);

        $this->fire('created', 'shortlists', ['id' => (string) Str::uuid()]);

        Event::assertNotDispatched(RealtimeEvent::class);
    }

    public function test_only_chat_members_may_listen_to_a_conversation(): void
    {
        [$a, $b, $conv] = $this->pair();
        $outsider = $this->member();

        $this->assertTrue(RealtimeBridge::inConversation($a->id, $conv));
        $this->assertTrue(RealtimeBridge::inConversation($b->id, $conv));
        $this->assertFalse(RealtimeBridge::inConversation($outsider->id, $conv));
        $this->assertFalse(RealtimeBridge::inConversation($a->id, 'not-a-uuid'));
    }

    public function test_the_broadcast_login_route_needs_a_token(): void
    {
        app('auth')->forgetGuards();
        $this->flushHeaders();

        $this->postJson('/api/v1/broadcasting/auth', ['channel_name' => 'private-user.x', 'socket_id' => '1.1'])->assertStatus(401);
    }
}
