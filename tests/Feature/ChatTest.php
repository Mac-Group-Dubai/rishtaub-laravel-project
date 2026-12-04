<?php

namespace Tests\Feature;

use App\Models\Interest;
use App\Models\Message;
use App\Models\Profile;
use App\Models\User;
use App\Models\UserBlock;
use App\Models\UserQuota;
use Carbon\Carbon;
use Tests\ApiTestCase;

class ChatTest extends ApiTestCase
{
    private function makeMember(array $profile = []): User
    {
        $u = User::factory()->create();

        $p = new Profile();
        $p->id = $u->id;
        $p->email = $u->email;
        $p->fill(array_merge([
            'first_name' => 'Test', 'last_name' => 'Member', 'gender' => 'male',
            'dob' => now()->subYears(30)->toDateString(), 'phone' => '+923000000000',
        ], $profile));
        $p->save();

        UserQuota::create(['user_id' => $u->id, 'quota_reset_at' => now()->addDays(30)]);

        return $u;
    }

    private function makeAdmin(): User
    {
        return User::factory()->admin()->create();
    }

    private function as(User $user)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('test')->plainTextToken);
    }

    private function accept(User $sender, User $receiver): Interest
    {
        return Interest::create([
            'sender_id' => $sender->id, 'receiver_id' => $receiver->id,
            'status' => 'accepted', 'acted_at' => now(),
        ]);
    }

    // Two members with an accepted interest and an open conversation: returns the conversation id
    private function openChat(User $a, User $b): string
    {
        $this->accept($a, $b);

        return $this->as($a)->postJson('/api/v1/conversations', ['user_id' => $b->id])->json('data.conversation_id');
    }

    private function say(User $from, string $conversation, string $body)
    {
        return $this->as($from)->postJson("/api/v1/conversations/{$conversation}/messages", ['body' => $body]);
    }

    // A message with a chosen time, to test ordering and paging
    private function addMessage(string $conversation, User $from, string $body, string $when): Message
    {
        $m = new Message();
        $m->forceFill(['conversation_id' => $conversation, 'sender_id' => $from->id, 'body' => $body, 'created_at' => $when]);
        $m->save();

        return $m;
    }

    private function minutesAgo(int $n): string
    {
        return now()->subMinutes($n)->format('Y-m-d H:i:s');
    }

    // ---------- login needed ----------

    public function test_chat_routes_need_a_login(): void
    {
        $this->getJson('/api/v1/conversations')->assertStatus(401);
        $this->getJson('/api/v1/chatable-members')->assertStatus(401);
        $this->getJson('/api/v1/messages/unread')->assertStatus(401);
        $this->postJson('/api/v1/blocks', [])->assertStatus(401);
        $this->postJson('/api/v1/chat-reports', [])->assertStatus(401);
    }

    // ---------- who can chat ----------

    public function test_chatable_members_are_active_accepted_and_not_blocked(): void
    {
        $me = $this->makeMember();
        $ok = $this->makeMember(['first_name' => 'Ayesha']);
        $pending = $this->makeMember();
        $blocked = $this->makeMember();
        $inactive = $this->makeMember(['is_active' => false]);

        $this->accept($me, $ok);
        $this->accept($blocked, $me);
        $this->accept($me, $inactive);
        Interest::create(['sender_id' => $me->id, 'receiver_id' => $pending->id, 'status' => 'pending']);
        UserBlock::create(['blocker_id' => $me->id, 'blocked_id' => $blocked->id]);

        $this->as($me)->getJson('/api/v1/chatable-members')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.first_name', 'Ayesha')
            ->assertJsonMissingPath('data.0.phone');
    }

    // ---------- opening a conversation ----------

    public function test_opening_a_conversation_creates_it_once_for_both_members(): void
    {
        $a = $this->makeMember();
        $b = $this->makeMember();
        $this->accept($a, $b);

        $id = $this->as($a)->postJson('/api/v1/conversations', ['user_id' => $b->id])
            ->assertCreated()->json('data.conversation_id');

        $this->assertDatabaseCount('conversation_participants', 2);
        $this->assertDatabaseCount('message_read_states', 2);
        $this->assertDatabaseHas('conversations', ['id' => $id, 'created_by' => $a->id]);

        // asking again, from either side, gives the same chat and creates nothing new
        $this->as($a)->postJson('/api/v1/conversations', ['user_id' => $b->id])
            ->assertOk()->assertJsonPath('data.conversation_id', $id);
        $this->as($b)->postJson('/api/v1/conversations', ['user_id' => $a->id])
            ->assertOk()->assertJsonPath('data.conversation_id', $id);
        $this->assertDatabaseCount('conversations', 1);
    }

    public function test_conversation_needs_an_accepted_interest_no_block_and_not_yourself(): void
    {
        $a = $this->makeMember();
        $pending = $this->makeMember();
        $blocked = $this->makeMember();
        Interest::create(['sender_id' => $a->id, 'receiver_id' => $pending->id, 'status' => 'pending']);
        $this->accept($a, $blocked);
        UserBlock::create(['blocker_id' => $blocked->id, 'blocked_id' => $a->id]);

        $this->as($a)->postJson('/api/v1/conversations', ['user_id' => $pending->id])
            ->assertStatus(403)->assertJsonPath('code', 'not_eligible')->assertJsonPath('message', 'Users are not eligible to chat.');
        $this->as($a)->postJson('/api/v1/conversations', ['user_id' => $blocked->id])->assertStatus(403);
        $this->as($a)->postJson('/api/v1/conversations', ['user_id' => $a->id])
            ->assertStatus(422)->assertJsonValidationErrors(['user_id']);

        $this->assertDatabaseCount('conversations', 0);
    }

    // ---------- sending ----------

    public function test_member_can_send_a_message_and_it_is_trimmed(): void
    {
        $a = $this->makeMember(['first_name' => 'Ali']);
        $b = $this->makeMember();
        $chat = $this->openChat($a, $b);

        $this->say($a, $chat, '  Salam, kaise ho?  ')
            ->assertCreated()
            ->assertJsonPath('data.body', 'Salam, kaise ho?')
            ->assertJsonPath('data.from_me', true)
            ->assertJsonPath('data.sender.first_name', 'Ali')
            ->assertJsonMissingPath('data.sender.phone');

        $this->assertDatabaseHas('messages', ['conversation_id' => $chat, 'sender_id' => $a->id, 'body' => 'Salam, kaise ho?']);
        $this->assertNotNull(\App\Models\Conversation::find($chat)->last_message_at);

        $this->say($a, $chat, '   ')->assertStatus(422)->assertJsonValidationErrors(['body']);
        $this->say($a, $chat, str_repeat('x', 5001))->assertStatus(422)->assertJsonValidationErrors(['body']);
        $this->assertDatabaseCount('messages', 1);
    }

    public function test_sending_is_refused_when_chat_is_no_longer_allowed(): void
    {
        $a = $this->makeMember();
        $b = $this->makeMember();
        $stranger = $this->makeMember();
        $chat = $this->openChat($a, $b);

        // a stranger is not part of the conversation
        $this->say($stranger, $chat, 'hi')->assertStatus(404);

        // a block in either direction stops it
        UserBlock::create(['blocker_id' => $b->id, 'blocked_id' => $a->id]);
        $this->say($a, $chat, 'hi')->assertStatus(403)->assertJsonPath('code', 'chat_not_allowed');
        $this->say($b, $chat, 'hi')->assertStatus(403);
        UserBlock::query()->delete();

        // so does a blocked (inactive) member
        $this->say($a, $chat, 'works again')->assertCreated();
        Profile::where('id', $b->id)->update(['is_active' => false]);
        $this->say($a, $chat, 'hi')->assertStatus(403);
    }

    // ---------- reading messages ----------

    public function test_messages_come_oldest_first_and_page_backwards_like_the_live_site(): void
    {
        $a = $this->makeMember();
        $b = $this->makeMember();
        $chat = $this->openChat($a, $b);

        $m1 = $this->addMessage($chat, $a, 'one', $this->minutesAgo(10));
        $m2 = $this->addMessage($chat, $b, 'two', $this->minutesAgo(9));
        $m3 = $this->addMessage($chat, $a, 'three', $this->minutesAgo(8));
        $m4 = $this->addMessage($chat, $b, 'four', $this->minutesAgo(7));
        $m5 = $this->addMessage($chat, $a, 'five', $this->minutesAgo(6));

        // the newest two, shown oldest first
        $this->as($a)->getJson("/api/v1/conversations/{$chat}/messages?limit=2")
            ->assertOk()
            ->assertJsonPath('data.0.id', $m4->id)
            ->assertJsonPath('data.1.id', $m5->id)
            ->assertJsonPath('data.1.from_me', true)
            ->assertJsonPath('meta.has_more', true)
            ->assertJsonPath('meta.limit', 2);

        // "load more": older than the first one we have
        $this->as($a)->getJson("/api/v1/conversations/{$chat}/messages?limit=2&before={$m4->id}")
            ->assertOk()
            ->assertJsonPath('data.0.id', $m2->id)
            ->assertJsonPath('data.1.id', $m3->id)
            ->assertJsonPath('meta.has_more', true);

        $this->as($a)->getJson("/api/v1/conversations/{$chat}/messages?limit=2&before={$m2->id}")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $m1->id)->assertJsonPath('meta.has_more', false);

        // the live site used a timestamp for "before"
        $time = urlencode(Carbon::parse($m3->created_at)->toIso8601String());
        $this->as($a)->getJson("/api/v1/conversations/{$chat}/messages?before={$time}")
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $m1->id);

        // polling: only what is newer than the last message I have
        $this->as($a)->getJson("/api/v1/conversations/{$chat}/messages?after={$m3->id}")
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $m4->id)->assertJsonPath('meta.has_more', false);

        // bad cursors and strangers
        $this->as($a)->getJson("/api/v1/conversations/{$chat}/messages?before=not-a-date")
            ->assertStatus(422)->assertJsonValidationErrors(['before']);
        $this->as($a)->getJson("/api/v1/conversations/{$chat}/messages?limit=1000")
            ->assertStatus(422)->assertJsonValidationErrors(['limit']);
        $this->as($this->makeMember())->getJson("/api/v1/conversations/{$chat}/messages")->assertStatus(404);
    }

    // ---------- chat list, unread and read marks ----------

    public function test_chat_list_has_last_message_unread_count_and_block_flags(): void
    {
        $a = $this->makeMember();
        $b = $this->makeMember(['first_name' => 'Bilal']);
        $c = $this->makeMember(['first_name' => 'Chand']);
        $chatB = $this->openChat($a, $b);
        $chatC = $this->openChat($a, $c);

        $this->addMessage($chatB, $a, 'from me', $this->minutesAgo(10));
        $this->addMessage($chatC, $c, 'older from Chand', $this->minutesAgo(6));
        $this->addMessage($chatC, $c, 'latest from Chand', $this->minutesAgo(5));

        $rows = $this->as($a)->getJson('/api/v1/conversations')->assertOk()->assertJsonCount(2, 'data');
        $rows->assertJsonPath('data.0.conversation_id', $chatC)       // newest message first
            ->assertJsonPath('data.0.peer.first_name', 'Chand')
            ->assertJsonPath('data.0.last_message', 'latest from Chand')
            ->assertJsonPath('data.0.unread_count', 2)
            ->assertJsonPath('data.0.is_blocked', false)
            ->assertJsonPath('data.0.blocked_by_me', false)
            ->assertJsonMissingPath('data.0.peer.phone')
            ->assertJsonPath('data.1.conversation_id', $chatB)
            ->assertJsonPath('data.1.unread_count', 0);              // my own message is not unread

        // a block shows on both sides
        UserBlock::create(['blocker_id' => $a->id, 'blocked_id' => $b->id, 'conversation_id' => $chatB]);
        $this->as($a)->getJson('/api/v1/conversations')
            ->assertJsonPath('data.1.is_blocked', true)->assertJsonPath('data.1.blocked_by_me', true);
        $this->as($b)->getJson('/api/v1/conversations')
            ->assertJsonPath('data.0.is_blocked', true)->assertJsonPath('data.0.blocked_by_me', false);

        // a blocked (inactive) member disappears from the list
        Profile::where('id', $c->id)->update(['is_active' => false]);
        $this->as($a)->getJson('/api/v1/conversations')->assertJsonCount(1, 'data');
    }

    public function test_marking_read_clears_unread_until_a_new_message_arrives(): void
    {
        $a = $this->makeMember();
        $b = $this->makeMember();
        $chat = $this->openChat($a, $b);

        $this->say($a, $chat, 'first')->assertCreated();
        $last = $this->say($a, $chat, 'second')->assertCreated()->json('data.id');

        $this->as($b)->getJson('/api/v1/conversations')->assertJsonPath('data.0.unread_count', 2);

        $this->as($b)->postJson("/api/v1/conversations/{$chat}/read", ['last_message_id' => $last])->assertNoContent();
        $this->assertDatabaseHas('message_read_states', ['conversation_id' => $chat, 'user_id' => $b->id, 'last_read_message_id' => $last]);
        $this->as($b)->getJson('/api/v1/conversations')->assertJsonPath('data.0.unread_count', 0);

        // marking again updates the same row
        $this->as($b)->postJson("/api/v1/conversations/{$chat}/read", ['last_message_id' => $last])->assertNoContent();
        $this->assertDatabaseCount('message_read_states', 2);

        $this->say($a, $chat, 'third')->assertCreated();
        $this->as($b)->getJson('/api/v1/conversations')->assertJsonPath('data.0.unread_count', 1);
    }

    public function test_marking_read_checks_the_message_and_the_member(): void
    {
        $a = $this->makeMember();
        $b = $this->makeMember();
        $c = $this->makeMember();
        $chat = $this->openChat($a, $b);
        $otherChat = $this->openChat($a, $c);
        $foreign = $this->say($a, $otherChat, 'in another chat')->json('data.id');
        $mine = $this->say($a, $chat, 'hello')->json('data.id');

        $this->as($b)->postJson("/api/v1/conversations/{$chat}/read", ['last_message_id' => $foreign])
            ->assertStatus(422)->assertJsonValidationErrors(['last_message_id']);
        $this->as($b)->postJson("/api/v1/conversations/{$chat}/read", [])
            ->assertStatus(422)->assertJsonValidationErrors(['last_message_id']);
        $this->as($c)->postJson("/api/v1/conversations/{$chat}/read", ['last_message_id' => $mine])->assertStatus(404);
    }

    public function test_header_unread_messages_list_and_total(): void
    {
        $a = $this->makeMember(['first_name' => 'Ali']);
        $b = $this->makeMember();
        $chat = $this->openChat($a, $b);

        $this->say($a, $chat, 'one');
        $last = $this->say($a, $chat, 'two')->json('data.id');

        $this->as($b)->getJson('/api/v1/messages/unread')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total_unread', 2)
            ->assertJsonPath('data.0.sender.first_name', 'Ali');

        // my own messages never count for me
        $this->as($a)->getJson('/api/v1/messages/unread')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total_unread', 0);

        $this->as($b)->postJson("/api/v1/conversations/{$chat}/read", ['last_message_id' => $last])->assertNoContent();
        $this->as($b)->getJson('/api/v1/messages/unread')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total_unread', 0);
    }

    // ---------- blocking ----------

    public function test_blocking_stops_the_chat_and_unblocking_brings_it_back(): void
    {
        $a = $this->makeMember();
        $b = $this->makeMember(['first_name' => 'Bilal']);
        $chat = $this->openChat($a, $b);

        $this->as($a)->postJson('/api/v1/blocks', ['blocked_id' => $b->id, 'conversation_id' => $chat, 'reason' => 'Rude <b>words</b>'])
            ->assertCreated()
            ->assertJsonPath('data.blocked.first_name', 'Bilal')
            ->assertJsonPath('data.reason', 'Rude words');

        $this->as($a)->postJson('/api/v1/blocks', ['blocked_id' => $b->id, 'conversation_id' => $chat])
            ->assertStatus(409)->assertJsonPath('code', 'already_blocked');

        $this->say($b, $chat, 'hello?')->assertStatus(403);
        $this->as($a)->postJson('/api/v1/conversations', ['user_id' => $b->id])->assertStatus(403);
        $this->as($a)->getJson('/api/v1/blocks')->assertOk()->assertJsonCount(1, 'data');
        $this->as($b)->getJson('/api/v1/blocks')->assertOk()->assertJsonCount(0, 'data');

        // only the blocker can unblock
        $this->as($b)->deleteJson("/api/v1/blocks/{$a->id}")->assertStatus(404);
        $this->as($a)->deleteJson("/api/v1/blocks/{$b->id}")->assertNoContent();
        $this->say($b, $chat, 'hello again')->assertCreated();
    }

    public function test_block_input_is_checked(): void
    {
        $a = $this->makeMember();
        $b = $this->makeMember();
        $c = $this->makeMember();
        $chat = $this->openChat($a, $b);

        $this->as($a)->postJson('/api/v1/blocks', ['blocked_id' => $a->id])->assertStatus(422)->assertJsonValidationErrors(['blocked_id']);
        $this->as($a)->postJson('/api/v1/blocks', ['blocked_id' => $c->id, 'conversation_id' => $chat])
            ->assertStatus(422)->assertJsonValidationErrors(['blocked_id']);
        $this->as($c)->postJson('/api/v1/blocks', ['blocked_id' => $b->id, 'conversation_id' => $chat])->assertStatus(404);

        // a block without a conversation is allowed (the column is optional in the table)
        $this->as($a)->postJson('/api/v1/blocks', ['blocked_id' => $c->id])->assertCreated();
    }

    // ---------- reporting ----------

    public function test_member_can_report_the_other_member_or_one_message(): void
    {
        $a = $this->makeMember();
        $b = $this->makeMember();
        $c = $this->makeMember();
        $chat = $this->openChat($a, $b);
        $other = $this->openChat($a, $c);
        $bad = $this->say($b, $chat, 'bad message')->json('data.id');
        $foreign = $this->say($c, $other, 'in another chat')->json('data.id');

        $this->as($a)->postJson('/api/v1/chat-reports', [
            'reported_user_id' => $b->id, 'conversation_id' => $chat, 'message_id' => $bad, 'reason' => 'Spam <b>links</b>',
        ])->assertCreated()->assertJsonPath('data.reason', 'Spam links')->assertJsonPath('data.message_id', $bad);

        // the reports I made are mine only
        $this->as($a)->getJson('/api/v1/chat-reports')->assertOk()->assertJsonCount(1, 'data');
        $this->as($b)->getJson('/api/v1/chat-reports')->assertOk()->assertJsonCount(0, 'data');

        // checks
        $this->as($a)->postJson('/api/v1/chat-reports', ['reported_user_id' => $b->id, 'conversation_id' => $chat, 'reason' => ''])
            ->assertStatus(422)->assertJsonValidationErrors(['reason']);
        $this->as($a)->postJson('/api/v1/chat-reports', ['reported_user_id' => $a->id, 'conversation_id' => $chat, 'reason' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors(['reported_user_id']);
        $this->as($a)->postJson('/api/v1/chat-reports', ['reported_user_id' => $c->id, 'conversation_id' => $chat, 'reason' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors(['reported_user_id']);
        $this->as($a)->postJson('/api/v1/chat-reports', ['reported_user_id' => $b->id, 'conversation_id' => $chat, 'message_id' => $foreign, 'reason' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors(['message_id']);
        $this->as($c)->postJson('/api/v1/chat-reports', ['reported_user_id' => $b->id, 'conversation_id' => $chat, 'reason' => 'x'])->assertStatus(404);
    }

    // ---------- admin ----------

    public function test_admin_chat_routes_are_closed_to_guests_and_members(): void
    {
        $this->getJson('/api/v1/admin/conversations')->assertStatus(401);
        $this->as($this->makeMember())->getJson('/api/v1/admin/conversations')->assertStatus(403);
        $this->as($this->makeMember())->getJson('/api/v1/admin/chat-reports')->assertStatus(403);
        $this->as($this->makeMember())->getJson('/api/v1/admin/user-blocks')->assertStatus(403);
    }

    public function test_admin_can_read_conversations_and_remove_a_message(): void
    {
        $admin = $this->makeAdmin();
        $a = $this->makeMember();
        $b = $this->makeMember();
        $c = $this->makeMember();
        $chat = $this->openChat($a, $b);
        $this->openChat($a, $c);
        $messageId = $this->say($a, $chat, 'remove me')->json('data.id');
        $this->say($b, $chat, 'stay')->assertCreated();

        $this->as($admin)->getJson('/api/v1/admin/conversations')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonCount(2, 'data.0.participants')
            ->assertJsonPath('data.0.participants.0.phone', '+923000000000');
        $this->as($admin)->getJson("/api/v1/admin/conversations?user_id={$b->id}")->assertOk()->assertJsonCount(1, 'data');

        $this->as($admin)->deleteJson("/api/v1/admin/messages/{$messageId}")->assertNoContent();
        $this->assertSoftDeleted('messages', ['id' => $messageId]);

        // members no longer see it, the admin still does (with deleted_at) for the record
        $this->as($b)->getJson("/api/v1/conversations/{$chat}/messages")->assertOk()->assertJsonCount(1, 'data');
        $this->as($admin)->getJson("/api/v1/admin/conversations/{$chat}/messages")->assertOk()->assertJsonCount(2, 'data');
        $this->as($admin)->getJson("/api/v1/admin/conversations/{$chat}/messages")
            ->assertJsonPath('data.1.deleted_at', fn ($value) => $value !== null);

        $this->assertDatabaseHas('audit_logs', ['action' => 'message.delete', 'table_name' => 'messages', 'record_id' => $messageId]);
    }

    public function test_admin_can_see_and_remove_reports_and_blocks(): void
    {
        $admin = $this->makeAdmin();
        $a = $this->makeMember();
        $b = $this->makeMember();
        $chat = $this->openChat($a, $b);
        $bad = $this->say($b, $chat, 'bad message')->json('data.id');

        $reportId = $this->as($a)->postJson('/api/v1/chat-reports', [
            'reported_user_id' => $b->id, 'conversation_id' => $chat, 'message_id' => $bad, 'reason' => 'Abuse',
        ])->json('data.id');
        $this->as($a)->postJson('/api/v1/blocks', ['blocked_id' => $b->id, 'conversation_id' => $chat])->assertCreated();
        $blockId = UserBlock::first()->id;

        $this->as($admin)->getJson('/api/v1/admin/chat-reports')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.reporter.phone', '+923000000000')
            ->assertJsonPath('data.0.message.body', 'bad message');
        $this->as($admin)->getJson("/api/v1/admin/chat-reports?reported_user_id={$b->id}")->assertOk()->assertJsonCount(1, 'data');
        $this->as($admin)->getJson("/api/v1/admin/chat-reports/{$reportId}")->assertOk()->assertJsonPath('data.reason', 'Abuse');
        $this->as($admin)->getJson('/api/v1/admin/user-blocks')->assertOk()->assertJsonCount(1, 'data');

        $this->as($admin)->deleteJson("/api/v1/admin/chat-reports/{$reportId}")->assertNoContent();
        $this->assertDatabaseMissing('chat_reports', ['id' => $reportId]);

        // removing a block lets the two members chat again
        $this->say($b, $chat, 'blocked now')->assertStatus(403);
        $this->as($admin)->deleteJson("/api/v1/admin/user-blocks/{$blockId}")->assertNoContent();
        $this->say($b, $chat, 'unblocked')->assertCreated();

        $this->assertDatabaseHas('audit_logs', ['action' => 'chat_report.delete']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user_block.delete']);
    }
}
