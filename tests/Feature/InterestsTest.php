<?php

namespace Tests\Feature;

use App\Models\Interest;
use App\Models\Profile;
use App\Models\User;
use App\Models\UserQuota;
use Tests\ApiTestCase;

class InterestsTest extends ApiTestCase
{
    // A member whose profile has all 10 fields the live site asks for before an interest can be sent
    private function makeMember(array $profile = [], bool $complete = true): User
    {
        $u = User::factory()->create();

        $base = [
            'first_name' => 'Test', 'last_name' => 'Member', 'gender' => 'male',
            'dob' => now()->subYears(30)->toDateString(), 'phone' => '+923000000000',
        ];
        if ($complete) {
            $base += [
                'city' => 'Karachi', 'country' => 'Pakistan', 'religion' => 'Islam',
                'education' => "Bachelor's", 'profession' => 'Engineer', 'about' => 'Hello there',
            ];
        }

        $p = new Profile();
        $p->id = $u->id;
        $p->email = $u->email;
        $p->fill(array_merge($base, $profile));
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

    private function sendInterest(User $from, User $to): void
    {
        $this->as($from)->postJson('/api/v1/interests', ['receiver_id' => $to->id])->assertCreated();
    }

    // ---------- login needed ----------

    public function test_interest_routes_need_a_login(): void
    {
        $this->getJson('/api/v1/interests/sent')->assertStatus(401);
        $this->getJson('/api/v1/interests/received')->assertStatus(401);
        $this->postJson('/api/v1/interests', [])->assertStatus(401);
    }

    // ---------- sending ----------

    public function test_member_can_send_an_interest(): void
    {
        $a = $this->makeMember(['first_name' => 'Ali']);
        $b = $this->makeMember(['first_name' => 'Ayesha', 'gender' => 'female']);

        $this->as($a)->postJson('/api/v1/interests', ['receiver_id' => $b->id])
            ->assertCreated()
            ->assertJsonPath('message', 'Interest sent!')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.from_me', true)
            ->assertJsonPath('data.receiver.first_name', 'Ayesha')
            ->assertJsonMissingPath('data.receiver.phone');

        $this->assertDatabaseHas('interests', ['sender_id' => $a->id, 'receiver_id' => $b->id, 'status' => 'pending']);
    }

    public function test_incomplete_profile_cannot_send_an_interest_and_gets_the_live_message(): void
    {
        $a = $this->makeMember([], false);
        $b = $this->makeMember();

        $this->as($a)->postJson('/api/v1/interests', ['receiver_id' => $b->id])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Complete your profile first. Missing: city, country, religion...')
            ->assertJsonPath('code', 'profile_incomplete')
            ->assertJsonCount(6, 'missing');

        $this->assertDatabaseCount('interests', 0);
    }

    public function test_cannot_send_twice_to_yourself_to_a_blocked_member_or_as_an_admin(): void
    {
        $a = $this->makeMember();
        $b = $this->makeMember();
        $blocked = $this->makeMember(['is_active' => false]);

        $this->sendInterest($a, $b);

        $this->as($a)->postJson('/api/v1/interests', ['receiver_id' => $b->id])
            ->assertStatus(409)->assertJsonPath('code', 'already_sent');

        $this->as($a)->postJson('/api/v1/interests', ['receiver_id' => $a->id])
            ->assertStatus(422)->assertJsonValidationErrors(['receiver_id']);

        $this->as($a)->postJson('/api/v1/interests', ['receiver_id' => $blocked->id])
            ->assertStatus(422)->assertJsonValidationErrors(['receiver_id']);

        $this->as($this->makeAdmin())->postJson('/api/v1/interests', ['receiver_id' => $b->id])->assertStatus(403);

        $this->assertDatabaseCount('interests', 1);
    }

    // ---------- lists ----------

    public function test_sent_and_received_lists_show_the_other_member(): void
    {
        $a = $this->makeMember(['first_name' => 'Ali']);
        $b = $this->makeMember(['first_name' => 'Ayesha']);
        $this->sendInterest($a, $b);

        $this->as($a)->getJson('/api/v1/interests/sent')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.receiver.id', $b->id)
            ->assertJsonPath('data.0.from_me', true);

        $this->as($b)->getJson('/api/v1/interests/received')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sender.id', $a->id)
            ->assertJsonPath('data.0.sender.first_name', 'Ali')
            ->assertJsonPath('data.0.from_me', false)
            ->assertJsonMissingPath('data.0.sender.phone');

        // nothing leaks to the wrong side
        $this->as($b)->getJson('/api/v1/interests/sent')->assertOk()->assertJsonCount(0, 'data');
        $this->as($a)->getJson('/api/v1/interests/received')->assertOk()->assertJsonCount(0, 'data');

        $this->as($b)->getJson('/api/v1/interests/received?status=pending&per_page=5')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.per_page', 5);
        $this->as($b)->getJson('/api/v1/interests/received?status=accepted')->assertOk()->assertJsonCount(0, 'data');
        $this->as($b)->getJson('/api/v1/interests/received?status=banana')->assertStatus(422);
    }

    public function test_a_blocked_senders_profile_is_hidden_in_the_received_list(): void
    {
        $a = $this->makeMember();
        $b = $this->makeMember();
        $this->sendInterest($a, $b);

        Profile::where('id', $a->id)->update(['is_active' => false]);

        $this->as($b)->getJson('/api/v1/interests/received')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.sender', null);
    }

    // ---------- answering ----------

    public function test_receiver_can_accept_and_it_is_recorded(): void
    {
        $a = $this->makeMember();
        $b = $this->makeMember();
        $this->sendInterest($a, $b);
        $id = Interest::first()->id;

        $this->as($b)->patchJson("/api/v1/interests/{$id}", ['status' => 'accepted'])
            ->assertOk()
            ->assertJsonPath('data.status', 'accepted')
            ->assertJsonPath('data.sender.id', $a->id);

        $this->assertNotNull(Interest::find($id)->acted_at);
    }

    public function test_receiver_can_decline(): void
    {
        $a = $this->makeMember();
        $b = $this->makeMember();
        $this->sendInterest($a, $b);
        $id = Interest::first()->id;

        $this->as($b)->patchJson("/api/v1/interests/{$id}", ['status' => 'rejected'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');
    }

    public function test_only_the_receiver_can_answer_and_only_once(): void
    {
        $a = $this->makeMember();
        $b = $this->makeMember();
        $stranger = $this->makeMember();
        $this->sendInterest($a, $b);
        $id = Interest::first()->id;

        // the sender cannot accept their own interest, a stranger cannot even see it
        $this->as($a)->patchJson("/api/v1/interests/{$id}", ['status' => 'accepted'])->assertStatus(403);
        $this->as($stranger)->patchJson("/api/v1/interests/{$id}", ['status' => 'accepted'])->assertStatus(404);
        $this->as($b)->patchJson("/api/v1/interests/{$id}", ['status' => 'banana'])
            ->assertStatus(422)->assertJsonValidationErrors(['status']);

        $this->as($b)->patchJson("/api/v1/interests/{$id}", ['status' => 'accepted'])->assertOk();
        $this->as($b)->patchJson("/api/v1/interests/{$id}", ['status' => 'rejected'])
            ->assertStatus(422)->assertJsonPath('message', 'This interest was already answered.');

        $this->assertSame('accepted', Interest::find($id)->status);
    }

    // ---------- withdrawing ----------

    public function test_sender_can_withdraw_a_pending_interest_only(): void
    {
        $a = $this->makeMember();
        $b = $this->makeMember();
        $c = $this->makeMember();

        $this->sendInterest($a, $b);
        $this->sendInterest($a, $c);
        $pending = Interest::where('receiver_id', $b->id)->first()->id;
        $accepted = Interest::where('receiver_id', $c->id)->first()->id;

        $this->as($c)->patchJson("/api/v1/interests/{$accepted}", ['status' => 'accepted'])->assertOk();

        // the receiver cannot withdraw it, the sender can
        $this->as($b)->deleteJson("/api/v1/interests/{$pending}")->assertStatus(403);
        $this->as($a)->deleteJson("/api/v1/interests/{$pending}")->assertNoContent();
        $this->as($a)->deleteJson("/api/v1/interests/{$pending}")->assertStatus(404);

        // an accepted interest stays (it is what allows the chat)
        $this->as($a)->deleteJson("/api/v1/interests/{$accepted}")->assertStatus(422);
        $this->assertDatabaseHas('interests', ['id' => $accepted]);
    }

    // ---------- interest between two members ----------

    public function test_interest_between_me_and_one_profile(): void
    {
        $a = $this->makeMember();
        $b = $this->makeMember();

        $this->as($a)->getJson("/api/v1/interests/with/{$b->id}")->assertOk()->assertJsonPath('data', null);

        $this->sendInterest($a, $b);

        $this->as($a)->getJson("/api/v1/interests/with/{$b->id}")
            ->assertOk()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.from_me', true);

        $this->as($b)->getJson("/api/v1/interests/with/{$a->id}")
            ->assertOk()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.from_me', false);

        $id = Interest::first()->id;
        $this->as($b)->patchJson("/api/v1/interests/{$id}", ['status' => 'accepted'])->assertOk();

        $this->as($a)->getJson("/api/v1/interests/with/{$b->id}")->assertOk()->assertJsonPath('data.status', 'accepted');
    }

    // ---------- admin ----------

    public function test_admin_interest_routes_are_closed_to_guests_and_members(): void
    {
        $this->getJson('/api/v1/admin/interests')->assertStatus(401);
        $this->as($this->makeMember())->getJson('/api/v1/admin/interests')->assertStatus(403);
    }

    public function test_admin_can_list_filter_change_and_delete_interests(): void
    {
        $admin = $this->makeAdmin();
        $a = $this->makeMember();
        $b = $this->makeMember();
        $c = $this->makeMember();
        $this->sendInterest($a, $b);
        $this->sendInterest($a, $c);
        $first = Interest::where('receiver_id', $b->id)->first();
        $this->as($b)->patchJson("/api/v1/interests/{$first->id}", ['status' => 'accepted'])->assertOk();

        $this->as($admin)->getJson('/api/v1/admin/interests')->assertOk()->assertJsonCount(2, 'data');
        $this->as($admin)->getJson('/api/v1/admin/interests?status=accepted')->assertOk()->assertJsonCount(1, 'data');
        $this->as($admin)->getJson("/api/v1/admin/interests?sender_id={$a->id}&status=pending")->assertOk()->assertJsonCount(1, 'data');

        // the admin sees both profiles in full, phone included
        $this->as($admin)->getJson("/api/v1/admin/interests/{$first->id}")
            ->assertOk()
            ->assertJsonPath('data.sender.phone', '+923000000000')
            ->assertJsonPath('data.receiver.id', $b->id);

        $this->as($admin)->patchJson("/api/v1/admin/interests/{$first->id}", ['status' => 'rejected'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->as($admin)->patchJson("/api/v1/admin/interests/{$first->id}", ['status' => 'banana'])->assertStatus(422);

        // the admin can remove any interest, also an answered one
        $this->as($admin)->deleteJson("/api/v1/admin/interests/{$first->id}")->assertNoContent();
        $this->assertDatabaseMissing('interests', ['id' => $first->id]);

        $this->assertDatabaseHas('audit_logs', ['action' => 'interest.update', 'table_name' => 'interests']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'interest.delete', 'table_name' => 'interests']);
    }
}
