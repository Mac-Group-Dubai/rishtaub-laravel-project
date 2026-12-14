<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use App\Support\ProfilePhotos;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\ApiTestCase;

class PhotosTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    private function member(array $profile = [], ?User $user = null): User
    {
        $user = $user ?? User::factory()->create();

        $row = new Profile();
        $row->id = $user->id;
        $row->email = $user->email;
        foreach (array_merge(['first_name' => 'Test', 'last_name' => 'User', 'gender' => 'male', 'dob' => '1995-01-01'], $profile) as $k => $v) {
            $row->{$k} = $v;
        }
        $row->save();

        return $user;
    }

    private function act(?User $user)
    {
        app('auth')->forgetGuards();
        $this->flushHeaders();

        return $user ? $this->withToken($user->createToken('t')->plainTextToken) : $this;
    }

    private function img(string $name = 'a.jpg', int $kb = 50): UploadedFile
    {
        return UploadedFile::fake()->image($name, 100, 100)->size($kb);
    }

    private function upload(User $user, string $uri, array $data)
    {
        return $this->act($user)->post('/api/v1/' . $uri, $data, ['Accept' => 'application/json']);
    }

    private function pathOf(string $url): string
    {
        return Str::after(Str::before($url, '?'), '/storage/');
    }

    private function interest(User $a, User $b, string $status): void
    {
        DB::table('interests')->insert([
            'id' => (string) Str::uuid(),
            'sender_id' => $a->id,
            'receiver_id' => $b->id,
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_photo_routes_need_a_login(): void
    {
        $routes = [
            ['POST', 'profile/avatar'], ['DELETE', 'profile/avatar'],
            ['GET', 'profile/gallery'], ['POST', 'profile/gallery'], ['DELETE', 'profile/gallery/x.jpg'],
            ['GET', 'profiles/' . Str::uuid() . '/gallery'],
        ];

        foreach ($routes as [$method, $uri]) {
            $this->act(null)->json($method, '/api/v1/' . $uri)->assertStatus(401);
        }
    }

    public function test_member_can_upload_replace_and_remove_the_avatar(): void
    {
        $u = $this->member();

        $url = $this->upload($u, 'profile/avatar', ['photo' => $this->img()])->assertOk()->json('data.photo');

        $this->assertStringContainsString("profile-photos/{$u->id}/avatar-", $url);
        $this->assertStringContainsString('?t=', $url);
        $this->assertSame($url, Profile::find($u->id)->photo);
        Storage::disk('public')->assertExists($this->pathOf($url));

        $url2 = $this->upload($u, 'profile/avatar', ['photo' => $this->img('b.png')])->assertOk()->json('data.photo');

        $this->assertNotSame($this->pathOf($url), $this->pathOf($url2));
        Storage::disk('public')->assertMissing($this->pathOf($url));
        Storage::disk('public')->assertExists($this->pathOf($url2));

        $this->act($u)->deleteJson('/api/v1/profile/avatar')->assertNoContent();

        $this->assertNull(Profile::find($u->id)->photo);
        Storage::disk('public')->assertMissing($this->pathOf($url2));
    }

    public function test_avatar_must_be_a_small_image(): void
    {
        $u = $this->member();

        $this->upload($u, 'profile/avatar', [])->assertStatus(422)->assertJsonValidationErrors(['photo']);
        $this->upload($u, 'profile/avatar', ['photo' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')])
            ->assertStatus(422)->assertJsonValidationErrors(['photo']);
        $this->upload($u, 'profile/avatar', ['photo' => $this->img('big.jpg', 6000)])
            ->assertStatus(422)->assertJsonValidationErrors(['photo']);

        $this->assertNull(Profile::find($u->id)->photo);
    }

    public function test_blocked_member_and_admin_without_profile_cannot_upload(): void
    {
        $blocked = $this->member(['is_active' => false]);
        $this->upload($blocked, 'profile/avatar', ['photo' => $this->img()])->assertStatus(403);

        $admin = User::factory()->admin()->create();
        $this->upload($admin, 'profile/avatar', ['photo' => $this->img()])->assertStatus(404);
        $this->act($admin)->getJson('/api/v1/profile/gallery')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_gallery_upload_list_limit_and_delete(): void
    {
        $u = $this->member();

        $this->upload($u, 'profile/gallery', ['photos' => [$this->img('a.jpg'), $this->img('b.png')]])
            ->assertCreated()->assertJsonCount(2, 'data');

        $list = $this->act($u)->getJson('/api/v1/profile/gallery')->assertOk()->assertJsonCount(2, 'data')->json('data');
        $this->assertArrayHasKey('name', $list[0]);
        $this->assertArrayHasKey('url', $list[0]);

        // 2 + 9 is over the limit of 10
        $nine = array_map(fn ($i) => $this->img("n{$i}.jpg"), range(1, 9));
        $this->upload($u, 'profile/gallery', ['photos' => $nine])->assertStatus(422)->assertJsonPath('code', 'gallery_limit');

        $eight = array_map(fn ($i) => $this->img("m{$i}.jpg"), range(1, 8));
        $this->upload($u, 'profile/gallery', ['photos' => $eight])->assertCreated();
        $this->upload($u, 'profile/gallery', ['photos' => [$this->img()]])->assertStatus(422);

        $this->act($u)->getJson('/api/v1/profile/gallery')->assertJsonCount(10, 'data');

        $name = $list[0]['name'];
        $this->act($u)->deleteJson("/api/v1/profile/gallery/{$name}")->assertNoContent();
        $this->act($u)->deleteJson("/api/v1/profile/gallery/{$name}")->assertStatus(404);
        $this->act($u)->getJson('/api/v1/profile/gallery')->assertJsonCount(9, 'data');
    }

    public function test_gallery_rejects_bad_files_and_cannot_touch_other_members(): void
    {
        $a = $this->member();
        $b = $this->member();

        $this->upload($a, 'profile/gallery', [])->assertStatus(422);
        $this->upload($a, 'profile/gallery', ['photos' => [UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')]])->assertStatus(422);

        $theirs = ProfilePhotos::addGallery($b->id, $this->img());

        $this->act($a)->deleteJson('/api/v1/profile/gallery/' . $theirs['name'])->assertStatus(404);
        $this->act($a)->deleteJson('/api/v1/profile/gallery/bad%20name.jpg')->assertStatus(404);
        $this->assertCount(1, ProfilePhotos::gallery($b->id));
    }

    public function test_other_members_see_the_gallery_only_after_an_accepted_interest(): void
    {
        $a = $this->member();
        $b = $this->member();
        ProfilePhotos::addGallery($b->id, $this->img());

        $this->act($a)->getJson("/api/v1/profiles/{$b->id}/gallery")->assertOk()->assertJsonCount(0, 'data');

        $this->interest($a, $b, 'pending');
        $this->act($a)->getJson("/api/v1/profiles/{$b->id}/gallery")->assertJsonCount(0, 'data');

        DB::table('interests')->update(['status' => 'accepted']);
        $this->act($a)->getJson("/api/v1/profiles/{$b->id}/gallery")->assertJsonCount(1, 'data');
        $this->act($b)->getJson("/api/v1/profiles/{$b->id}/gallery")->assertJsonCount(1, 'data');
    }

    public function test_admin_can_remove_photos_and_members_cannot(): void
    {
        $u = $this->member();
        $admin = User::factory()->admin()->create();

        $this->upload($u, 'profile/avatar', ['photo' => $this->img()])->assertOk();
        $photo = ProfilePhotos::addGallery($u->id, $this->img());

        $this->act($u)->deleteJson("/api/v1/admin/profiles/{$u->id}/avatar")->assertStatus(403);
        $this->act($u)->deleteJson("/api/v1/admin/profiles/{$u->id}/gallery/{$photo['name']}")->assertStatus(403);

        $this->act($admin)->deleteJson("/api/v1/admin/profiles/{$u->id}/gallery/{$photo['name']}")->assertNoContent();
        $this->assertCount(0, ProfilePhotos::gallery($u->id));

        $this->act($admin)->deleteJson("/api/v1/admin/profiles/{$u->id}/avatar")->assertNoContent();
        $this->assertNull(Profile::find($u->id)->photo);

        $this->act($admin)->deleteJson('/api/v1/admin/profiles/' . Str::uuid() . '/avatar')->assertStatus(404);
    }
}
