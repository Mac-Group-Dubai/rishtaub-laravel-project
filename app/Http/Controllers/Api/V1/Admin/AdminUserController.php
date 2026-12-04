<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminUserStoreRequest;
use App\Http\Requests\AdminUserUpdateRequest;
use App\Http\Resources\AdminUserResource;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

// Login accounts (users table): who is an admin, who has verified the email
class AdminUserController extends Controller
{
    use ApiHelpers;

    // GET /api/v1/admin/users?role=admin&verified=0&q=email
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = User::query()->with('profile')->orderByDesc('created_at');

        if ($role = $request->query('role')) {
            $query->where('role', (string) $role);
        }

        if ($request->has('verified')) {
            $request->boolean('verified')
                ? $query->whereNotNull('email_verified_at')
                : $query->whereNull('email_verified_at');
        }

        if ($q = $request->query('q')) {
            $query->where('email', 'like', $this->like((string) $q));
        }

        return AdminUserResource::collection($query->paginate($this->perPage($request, 20)));
    }

    public function show(string $user): AdminUserResource
    {
        return new AdminUserResource(User::with('profile')->findOrFail($user));
    }

    // POST /api/v1/admin/users   body: { "email": "...", "password": "..." }   (creates another admin)
    public function store(AdminUserStoreRequest $request): JsonResponse
    {
        $user = new User();
        $user->email = $request->validated()['email'];
        $user->password = $request->validated()['password'];
        $user->role = 'admin';
        $user->email_verified_at = now();
        $user->save();

        Audit::log($request, 'user.create_admin', 'users', $user->id, null, ['email' => $user->email, 'role' => 'admin']);

        return (new AdminUserResource($user->refresh()->load('profile')))->response()->setStatusCode(201);
    }

    // PUT/PATCH /api/v1/admin/users/{id}   body: role (user | admin), email_verified (true | false)
    public function update(AdminUserUpdateRequest $request, string $user): JsonResponse|AdminUserResource
    {
        $model = User::findOrFail($user);
        $data = $request->validated();

        // an admin cannot take their own admin rights away (nobody would be left to fix it)
        if (isset($data['role']) && $data['role'] !== $model->role && $model->id === $request->user()->id) {
            return response()->json(['message' => 'You cannot change your own role.'], 422);
        }

        $old = ['role' => $model->role, 'email_verified_at' => $model->email_verified_at];

        $roleChanged = isset($data['role']) && $data['role'] !== $model->role;

        if (isset($data['role'])) {
            $model->role = $data['role'];
        }

        if (array_key_exists('email_verified', $data)) {
            $model->email_verified_at = $data['email_verified'] ? ($model->email_verified_at ?? now()) : null;
        }

        $model->save();

        // a changed role signs the person out everywhere, so the new rights apply from the next login
        if ($roleChanged) {
            $model->tokens()->delete();
        }

        Audit::log($request, 'user.update', 'users', $model->id, $old, [
            'role' => $model->role,
            'email_verified_at' => $model->email_verified_at,
        ]);

        return new AdminUserResource($model->refresh()->load('profile'));
    }
}
