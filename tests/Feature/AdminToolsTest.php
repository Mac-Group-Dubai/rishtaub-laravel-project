<?php

namespace Tests\Feature;

use App\Models\AdminNotification;
use App\Models\ContactSubmission;
use App\Models\Interest;
use App\Models\Profile;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\UserQuota;
use Tests\ApiTestCase;

class AdminToolsTest extends ApiTestCase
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

    // ---------- support tickets: the member side ----------

    public function test_member_opens_a_ticket_and_cannot_set_status_priority_or_owner(): void
    {
        $a = $this->makeMember();
        $b = $this->makeMember();

        $this->as($a)->postJson('/api/v1/support-tickets', [
            'subject' => '<b>Help</b> needed', 'message' => 'I cannot see photos',
            'status' => 'resolved', 'priority' => 'high', 'user_id' => $b->id,
        ])
            ->assertCreated()
            ->assertJsonPath('data.subject', 'Help needed')
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.priority', 'medium')
            ->assertJsonPath('data.user_id', $a->id)
            ->assertJsonMissingPath('data.user');

        $this->as($a)->postJson('/api/v1/support-tickets', [])
            ->assertStatus(422)->assertJsonValidationErrors(['subject', 'message']);
    }

    public function test_member_sees_only_their_own_tickets_and_can_edit_while_open(): void
    {
        $a = $this->makeMember();
        $b = $this->makeMember();
        $id = $this->as($a)->postJson('/api/v1/support-tickets', ['subject' => 'First', 'message' => 'Text'])->json('data.id');

        $this->as($a)->getJson('/api/v1/support-tickets')->assertOk()->assertJsonCount(1, 'data');
        $this->as($a)->getJson('/api/v1/support-tickets?status=closed')->assertOk()->assertJsonCount(0, 'data');
        $this->as($b)->getJson('/api/v1/support-tickets')->assertOk()->assertJsonCount(0, 'data');
        $this->as($b)->getJson("/api/v1/support-tickets/{$id}")->assertStatus(404);
        $this->as($b)->patchJson("/api/v1/support-tickets/{$id}", ['message' => 'hack'])->assertStatus(404);

        $this->as($a)->getJson("/api/v1/support-tickets/{$id}")->assertOk()->assertJsonPath('data.subject', 'First');

        // status in the body is ignored, the message is updated
        $this->as($a)->patchJson("/api/v1/support-tickets/{$id}", ['message' => 'Updated text', 'status' => 'closed'])
            ->assertOk()->assertJsonPath('data.message', 'Updated text')->assertJsonPath('data.status', 'open');

        // once the admin starts working on it, the member can no longer edit it
        SupportTicket::where('id', $id)->update(['status' => 'in_progress']);
        $this->as($a)->patchJson("/api/v1/support-tickets/{$id}", ['message' => 'Too late'])
            ->assertStatus(422)->assertJsonPath('message', 'Only an open ticket can be edited.');
    }

    // ---------- support tickets: the admin side ----------

    public function test_admin_manages_tickets(): void
    {
        $admin = $this->makeAdmin();
        $a = $this->makeMember(['first_name' => 'Ayesha']);
        $b = $this->makeMember();
        $first = $this->as($a)->postJson('/api/v1/support-tickets', ['subject' => 'Photo problem', 'message' => 'Cannot upload'])->json('data.id');
        $this->as($b)->postJson('/api/v1/support-tickets', ['subject' => 'Billing', 'message' => 'Question about plan']);

        $this->as($admin)->getJson('/api/v1/admin/support-tickets')
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.user.phone', '+923000000000');
        $this->as($admin)->getJson("/api/v1/admin/support-tickets?user_id={$a->id}")->assertOk()->assertJsonCount(1, 'data');
        $this->as($admin)->getJson('/api/v1/admin/support-tickets?q=billing')->assertOk()->assertJsonCount(1, 'data');
        $this->as($admin)->getJson('/api/v1/admin/support-tickets?status=open&priority=medium')->assertOk()->assertJsonCount(2, 'data');
        $this->as($admin)->getJson("/api/v1/admin/support-tickets/{$first}")->assertOk()->assertJsonPath('data.user.first_name', 'Ayesha');

        $this->as($admin)->patchJson("/api/v1/admin/support-tickets/{$first}", ['status' => 'resolved', 'priority' => 'high'])
            ->assertOk()->assertJsonPath('data.status', 'resolved')->assertJsonPath('data.priority', 'high');
        $this->as($admin)->patchJson("/api/v1/admin/support-tickets/{$first}", ['status' => 'banana'])
            ->assertStatus(422)->assertJsonValidationErrors(['status']);

        $this->as($admin)->deleteJson("/api/v1/admin/support-tickets/{$first}")->assertNoContent();
        $this->assertDatabaseMissing('support_tickets', ['id' => $first]);

        $this->assertDatabaseHas('audit_logs', ['action' => 'support_ticket.update', 'table_name' => 'support_tickets']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'support_ticket.delete']);
    }

    public function test_admin_ticket_routes_are_closed_to_guests_and_members(): void
    {
        $this->getJson('/api/v1/admin/support-tickets')->assertStatus(401);
        $this->as($this->makeMember())->getJson('/api/v1/admin/support-tickets')->assertStatus(403);
        $this->as($this->makeMember())->getJson('/api/v1/admin/notifications')->assertStatus(403);
        $this->as($this->makeMember())->getJson('/api/v1/admin/audit-logs')->assertStatus(403);
        $this->as($this->makeMember())->getJson('/api/v1/admin/users')->assertStatus(403);
        $this->as($this->makeMember())->getJson('/api/v1/admin/stats/overview')->assertStatus(403);
    }

    // ---------- notifications ----------

    public function test_members_see_the_announcements_meant_for_them(): void
    {
        $admin = $this->makeAdmin();
        $ayesha = $this->makeMember(['gender' => 'female', 'plan' => 'free']);
        $bilal = $this->makeMember(['gender' => 'male', 'plan' => 'premium']);

        foreach (['all', 'premium', 'male', 'female'] as $target) {
            $this->as($admin)->postJson('/api/v1/admin/notifications', [
                'title' => "For {$target}", 'body' => "Hello {$target}", 'target' => $target,
            ])->assertCreated()->assertJsonPath('data.target', $target)->assertJsonPath('data.sent_by', $admin->id);
        }

        // Ayesha: all + female. Bilal: all + premium + male. The target itself is not shown to members.
        $this->as($ayesha)->getJson('/api/v1/notifications')
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonMissingPath('data.0.target');
        $this->as($bilal)->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(3, 'data');
        $this->as($bilal)->getJson('/api/v1/notifications?per_page=2')
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 3);

        $this->flushHeaders();
        app('auth')->forgetGuards();
        $this->getJson('/api/v1/notifications')->assertStatus(401);
    }

    public function test_admin_can_edit_and_delete_announcements(): void
    {
        $admin = $this->makeAdmin();

        $id = $this->as($admin)->postJson('/api/v1/admin/notifications', ['title' => 'Maintenance <b>tonight</b>', 'body' => 'Short break'])
            ->assertCreated()->assertJsonPath('data.title', 'Maintenance tonight')->assertJsonPath('data.target', 'all')->json('data.id');

        $this->as($admin)->postJson('/api/v1/admin/notifications', ['title' => 'x', 'body' => 'y', 'target' => 'everyone'])
            ->assertStatus(422)->assertJsonValidationErrors(['target']);
        $this->as($admin)->postJson('/api/v1/admin/notifications', [])
            ->assertStatus(422)->assertJsonValidationErrors(['title', 'body']);

        $this->as($admin)->patchJson("/api/v1/admin/notifications/{$id}", ['target' => 'premium'])
            ->assertOk()->assertJsonPath('data.target', 'premium');
        $this->as($admin)->getJson('/api/v1/admin/notifications?target=premium')->assertOk()->assertJsonCount(1, 'data');
        $this->as($admin)->getJson("/api/v1/admin/notifications/{$id}")->assertOk();

        $this->as($admin)->deleteJson("/api/v1/admin/notifications/{$id}")->assertNoContent();
        $this->assertSame(0, AdminNotification::count());
    }

    // ---------- audit logs ----------

    public function test_audit_logs_can_be_listed_and_filtered(): void
    {
        $admin = $this->makeAdmin();
        $this->as($admin)->postJson('/api/v1/admin/notifications', ['title' => 'One', 'body' => 'Body'])->assertCreated();
        $this->as($admin)->postJson('/api/v1/admin/faqs', ['question' => 'Q?', 'answer' => 'A.'])->assertCreated();

        $this->as($admin)->getJson('/api/v1/admin/audit-logs')
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.admin_email', $admin->email)
            ->assertJsonPath('data.0.admin_id', $admin->id);

        $this->as($admin)->getJson('/api/v1/admin/audit-logs?action=notification.create')->assertOk()->assertJsonCount(1, 'data');
        $this->as($admin)->getJson('/api/v1/admin/audit-logs?table_name=faqs')->assertOk()->assertJsonCount(1, 'data');
        $this->as($admin)->getJson("/api/v1/admin/audit-logs?admin_id={$admin->id}")->assertOk()->assertJsonCount(2, 'data');

        $today = now()->toDateString();
        $this->as($admin)->getJson("/api/v1/admin/audit-logs?from={$today}&to={$today}")->assertOk()->assertJsonCount(2, 'data');
        $this->as($admin)->getJson('/api/v1/admin/audit-logs?to=' . now()->subDays(2)->toDateString())->assertOk()->assertJsonCount(0, 'data');
        $this->as($admin)->getJson('/api/v1/admin/audit-logs?from=not-a-date')->assertStatus(422)->assertJsonValidationErrors(['from']);

        $id = $this->as($admin)->getJson('/api/v1/admin/audit-logs?action=faq.create')->json('data.0.id');
        $this->as($admin)->getJson("/api/v1/admin/audit-logs/{$id}")
            ->assertOk()->assertJsonPath('data.table_name', 'faqs')->assertJsonPath('data.new_data.question', 'Q?');
    }

    // ---------- login accounts ----------

    public function test_admin_can_create_another_admin_who_can_log_in(): void
    {
        $admin = $this->makeAdmin();

        $this->as($admin)->postJson('/api/v1/admin/users', ['email' => 'Boss2@Example.com', 'password' => 'strong-pass-1'])
            ->assertCreated()
            ->assertJsonPath('data.email', 'boss2@example.com')
            ->assertJsonPath('data.role', 'admin')
            ->assertJsonPath('data.email_verified', true);

        $this->as($admin)->postJson('/api/v1/admin/users', ['email' => 'boss2@example.com', 'password' => 'strong-pass-1'])
            ->assertStatus(422)->assertJsonValidationErrors(['email']);
        $this->as($admin)->postJson('/api/v1/admin/users', ['email' => 'weak@example.com', 'password' => 'short'])
            ->assertStatus(422)->assertJsonValidationErrors(['password']);

        $this->app['auth']->forgetGuards();
        $this->withHeaders([])->postJson('/api/v1/auth/login', ['email' => 'boss2@example.com', 'password' => 'strong-pass-1'])
            ->assertOk()->assertJsonPath('data.user.role', 'admin');

        // the password is never written to the audit trail
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.create_admin']);
        $this->assertStringNotContainsString('strong-pass-1', json_encode(\App\Models\AuditLog::all()->toArray()));
    }

    public function test_admin_lists_and_filters_accounts(): void
    {
        $admin = $this->makeAdmin();
        $member = $this->makeMember(['first_name' => 'Ayesha']);
        User::factory()->unverified()->create(['email' => 'pending@example.com']);

        $this->as($admin)->getJson('/api/v1/admin/users')->assertOk()->assertJsonCount(3, 'data');
        $this->as($admin)->getJson('/api/v1/admin/users?role=admin')->assertOk()->assertJsonCount(1, 'data');
        $this->as($admin)->getJson('/api/v1/admin/users?verified=0')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.email', 'pending@example.com');
        $this->as($admin)->getJson('/api/v1/admin/users?q=pending')->assertOk()->assertJsonCount(1, 'data');
        $this->as($admin)->getJson("/api/v1/admin/users/{$member->id}")
            ->assertOk()->assertJsonPath('data.profile.first_name', 'Ayesha')->assertJsonPath('data.role', 'user');
    }

    public function test_admin_can_change_a_role_and_verify_an_email(): void
    {
        $admin = $this->makeAdmin();
        $member = $this->makeMember();
        $oldToken = $member->createToken('old')->plainTextToken;

        $this->as($admin)->patchJson("/api/v1/admin/users/{$member->id}", ['role' => 'admin'])
            ->assertOk()->assertJsonPath('data.role', 'admin');

        // the role change signs the person out so the new rights start at the next login
        $this->assertSame(0, $member->tokens()->count());
        $this->app['auth']->forgetGuards();
        $this->withToken($oldToken)->getJson('/api/v1/auth/me')->assertStatus(401);

        $this->as($admin)->patchJson("/api/v1/admin/users/{$member->id}", ['email_verified' => false])
            ->assertOk()->assertJsonPath('data.email_verified', false);
        $this->as($admin)->patchJson("/api/v1/admin/users/{$member->id}", ['email_verified' => true])
            ->assertOk()->assertJsonPath('data.email_verified', true);
        $this->as($admin)->patchJson("/api/v1/admin/users/{$member->id}", ['role' => 'banana'])
            ->assertStatus(422)->assertJsonValidationErrors(['role']);

        $this->assertDatabaseHas('audit_logs', ['action' => 'user.update', 'record_id' => $member->id]);
    }

    public function test_an_admin_cannot_remove_their_own_admin_rights(): void
    {
        $admin = $this->makeAdmin();

        $this->as($admin)->patchJson("/api/v1/admin/users/{$admin->id}", ['role' => 'user'])
            ->assertStatus(422)->assertJsonPath('message', 'You cannot change your own role.');

        $this->assertSame('admin', $admin->fresh()->role);
    }

    // ---------- dashboard numbers ----------

    public function test_stats_overview_counts_everything(): void
    {
        $admin = $this->makeAdmin();
        $a = $this->makeMember();
        $b = $this->makeMember(['plan' => 'premium']);
        $this->makeMember(['is_active' => false]);

        Interest::create(['sender_id' => $a->id, 'receiver_id' => $b->id, 'status' => 'accepted', 'acted_at' => now()]);
        Interest::create(['sender_id' => $b->id, 'receiver_id' => $a->id, 'status' => 'pending']);
        SupportTicket::create(['user_id' => $a->id, 'subject' => 'S', 'message' => 'M', 'status' => 'open', 'priority' => 'medium']);
        SupportTicket::create(['user_id' => $a->id, 'subject' => 'S2', 'message' => 'M', 'status' => 'closed', 'priority' => 'low']);
        ContactSubmission::create(['name' => 'X', 'email' => 'x@example.com', 'message' => 'Hi', 'status' => 'unread']);

        $this->as($admin)->getJson('/api/v1/admin/stats/overview')
            ->assertOk()
            ->assertJsonPath('data.members.total', 3)
            ->assertJsonPath('data.members.active', 2)
            ->assertJsonPath('data.members.blocked', 1)
            ->assertJsonPath('data.members.premium', 1)
            ->assertJsonPath('data.members.new_today', 3)
            ->assertJsonPath('data.members.new_this_week', 3)
            ->assertJsonPath('data.accounts.total', 4)
            ->assertJsonPath('data.accounts.admins', 1)
            ->assertJsonPath('data.interests.total', 2)
            ->assertJsonPath('data.interests.pending', 1)
            ->assertJsonPath('data.interests.accepted', 1)
            ->assertJsonPath('data.interests.rejected', 0)
            ->assertJsonPath('data.support.open_tickets', 1)
            ->assertJsonPath('data.contact.unread', 1);
    }

    public function test_signups_per_day_fills_the_empty_days(): void
    {
        $admin = $this->makeAdmin();
        $this->makeMember();
        $this->makeMember();

        $this->as($admin)->getJson('/api/v1/admin/stats/signups?days=7')
            ->assertOk()
            ->assertJsonCount(7, 'data')
            ->assertJsonPath('data.6.date', now()->toDateString())
            ->assertJsonPath('data.6.count', 2)
            ->assertJsonPath('data.0.count', 0);

        $this->as($admin)->getJson('/api/v1/admin/stats/signups?days=1000')->assertStatus(422)->assertJsonValidationErrors(['days']);
    }
}
