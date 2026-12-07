<?php

namespace Tests\Feature;

use App\Models\BlogAuthor;
use App\Models\ContactSubmission;
use App\Models\Faq;
use App\Models\Plan;
use App\Models\Profile;
use App\Models\SuccessStory;
use App\Models\User;
use App\Models\UserQuota;
use Illuminate\Support\Str;
use Tests\ApiTestCase;

/**
 * Endpoints that the other test files only touched indirectly: the admin "list" and "show" screens
 * of the content, and the public "show" of one item.
 */
class CoverageGapsTest extends ApiTestCase
{
    private function adminToken(): string
    {
        return User::factory()->admin()->create()->createToken('test')->plainTextToken;
    }

    // ---------- blog authors ----------

    public function test_admin_manages_blog_authors(): void
    {
        $token = $this->adminToken();

        $id = $this->withToken($token)->postJson('/api/v1/admin/blog-authors', [
            'name' => 'Fatima <b>Malik</b>', 'title' => 'Counsellor', 'avatar' => 'https://example.com/a.jpg',
        ])->assertCreated()->assertJsonPath('data.name', 'Fatima Malik')->json('data.id');

        $this->withToken($token)->postJson('/api/v1/admin/blog-authors', [])
            ->assertStatus(422)->assertJsonValidationErrors(['name', 'title']);

        $this->withToken($token)->getJson('/api/v1/admin/blog-authors')->assertOk()->assertJsonCount(1, 'data');
        $this->withToken($token)->getJson('/api/v1/admin/blog-authors?q=fatima')->assertOk()->assertJsonCount(1, 'data');
        $this->withToken($token)->getJson('/api/v1/admin/blog-authors?q=nobody')->assertOk()->assertJsonCount(0, 'data');
        $this->withToken($token)->getJson("/api/v1/admin/blog-authors/{$id}")->assertOk()->assertJsonPath('data.title', 'Counsellor');

        $this->withToken($token)->patchJson("/api/v1/admin/blog-authors/{$id}", ['title' => 'Senior Counsellor'])
            ->assertOk()->assertJsonPath('data.title', 'Senior Counsellor');

        $this->withToken($token)->getJson('/api/v1/admin/blog-authors/' . Str::uuid())->assertStatus(404);
    }

    // ---------- blogs: the admin list shows drafts ----------

    public function test_admin_blog_list_includes_drafts(): void
    {
        $token = $this->adminToken();
        $author = BlogAuthor::create(['name' => 'A', 'title' => 'T']);

        foreach ([['live-post', true], ['draft-post', false]] as [$slug, $published]) {
            $this->withToken($token)->postJson('/api/v1/admin/blogs', [
                'slug' => $slug, 'title' => ucfirst($slug), 'author_id' => $author->id, 'published' => $published,
            ])->assertCreated();
        }

        $this->withToken($token)->getJson('/api/v1/admin/blogs')->assertOk()->assertJsonCount(2, 'data');
        $this->withToken($token)->getJson('/api/v1/admin/blogs?published=0')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.slug', 'draft-post')->assertJsonPath('data.0.published', false);
        $this->getJson('/api/v1/blogs')->assertOk()->assertJsonCount(1, 'data');
    }

    // ---------- faqs ----------

    public function test_faqs_admin_list_show_and_edit_and_public_show(): void
    {
        $token = $this->adminToken();
        $on = Faq::create(['question' => 'Visible?', 'answer' => 'Yes', 'sort_order' => 1, 'active' => true]);
        $off = Faq::create(['question' => 'Hidden?', 'answer' => 'No', 'sort_order' => 2, 'active' => false]);

        $this->withToken($token)->getJson('/api/v1/admin/faqs')->assertOk()->assertJsonCount(2, 'data');
        $this->withToken($token)->getJson('/api/v1/admin/faqs?active=0')->assertOk()->assertJsonCount(1, 'data');
        $this->withToken($token)->getJson("/api/v1/admin/faqs/{$off->id}")->assertOk()->assertJsonPath('data.active', false);

        $this->withToken($token)->patchJson("/api/v1/admin/faqs/{$off->id}", ['active' => true, 'answer' => 'Now yes'])
            ->assertOk()->assertJsonPath('data.active', true)->assertJsonPath('data.answer', 'Now yes');

        // public: one active faq opens, an inactive one does not
        $this->getJson("/api/v1/faqs/{$on->id}")->assertOk()->assertJsonPath('data.question', 'Visible?');
        $this->withToken($token)->patchJson("/api/v1/admin/faqs/{$on->id}", ['active' => false])->assertOk();
        $this->getJson("/api/v1/faqs/{$on->id}")->assertStatus(404);
    }

    // ---------- success stories ----------

    public function test_success_stories_admin_list_show_and_public_show(): void
    {
        $token = $this->adminToken();
        $shown = SuccessStory::create(['couple' => 'Shown', 'quote' => 'Q', 'published' => true, 'visible' => true]);
        $hidden = SuccessStory::create(['couple' => 'Hidden', 'quote' => 'Q', 'published' => true, 'visible' => false]);

        $this->withToken($token)->getJson('/api/v1/admin/success-stories')->assertOk()->assertJsonCount(2, 'data');
        $this->withToken($token)->getJson("/api/v1/admin/success-stories/{$hidden->id}")
            ->assertOk()->assertJsonPath('data.visible', false);

        $this->getJson("/api/v1/success-stories/{$shown->id}")->assertOk()->assertJsonPath('data.couple', 'Shown');
        $this->getJson("/api/v1/success-stories/{$hidden->id}")->assertStatus(404);
    }

    // ---------- plans ----------

    public function test_admin_can_open_an_inactive_plan_that_the_public_cannot(): void
    {
        $token = $this->adminToken();
        Plan::create(['id' => 'old', 'name' => 'Old', 'price' => 0, 'duration' => '30 Days', 'tagline' => 'x', 'active' => false, 'sort_order' => 1]);

        $this->withToken($token)->getJson('/api/v1/admin/plans/old')->assertOk()->assertJsonPath('data.active', false);
        $this->getJson('/api/v1/plans/old')->assertStatus(404);
    }

    // ---------- contact inbox and quota ----------

    public function test_admin_can_open_one_contact_message_and_one_quota(): void
    {
        $token = $this->adminToken();

        $message = ContactSubmission::create(['name' => 'Ali Khan', 'email' => 'ali@example.com', 'message' => 'Hello', 'status' => 'unread']);
        $this->withToken($token)->getJson("/api/v1/admin/contact-submissions/{$message->id}")
            ->assertOk()->assertJsonPath('data.message', 'Hello')->assertJsonPath('data.status', 'unread');

        $member = User::factory()->create();
        $profile = new Profile();
        $profile->id = $member->id;
        $profile->email = $member->email;
        $profile->fill(['first_name' => 'Test', 'last_name' => 'Member', 'gender' => 'male', 'dob' => '1995-01-01']);
        $profile->save();
        UserQuota::create(['user_id' => $member->id, 'quota_reset_at' => now()->addDays(30)]);

        $this->withToken($token)->getJson("/api/v1/admin/user-quota/{$member->id}")
            ->assertOk()->assertJsonPath('data.interests_remaining', 100);

        $this->withToken($token)->getJson('/api/v1/admin/user-quota/' . Str::uuid())->assertStatus(404);
    }
}
