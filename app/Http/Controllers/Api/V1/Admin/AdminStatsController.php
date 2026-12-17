<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\ChatReport;
use App\Models\ContactSubmission;
use App\Models\Conversation;
use App\Models\Interest;
use App\Models\Message;
use App\Models\Profile;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\UserBlock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Numbers for the admin dashboard
class AdminStatsController extends Controller
{
    // GET /api/v1/admin/ping   (quick check that the admin login works)
    public function ping(): JsonResponse
    {
        return response()->json(['message' => 'admin ok']);
    }

    // GET /api/v1/admin/stats/overview
    public function overview(): JsonResponse
    {
        $interests = Interest::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return response()->json(['data' => [
            'members' => [
                'total' => Profile::count(),
                'active' => Profile::where('is_active', true)->count(),
                'blocked' => Profile::where('is_active', false)->count(),
                'premium' => Profile::where('plan', 'premium')->count(),
                'new_today' => Profile::where('created_at', '>=', now()->startOfDay())->count(),
                'new_this_week' => Profile::where('created_at', '>=', now()->subDays(7))->count(),
            ],
            'accounts' => [
                'total' => User::count(),
                'admins' => User::where('role', 'admin')->count(),
                'unverified' => User::whereNull('email_verified_at')->count(),
            ],
            'interests' => [
                'total' => (int) $interests->sum(),
                'pending' => (int) ($interests['pending'] ?? 0),
                'accepted' => (int) ($interests['accepted'] ?? 0),
                'rejected' => (int) ($interests['rejected'] ?? 0),
                'withdrawn' => (int) ($interests['withdrawn'] ?? 0),
            ],
            'chat' => [
                'conversations' => Conversation::count(),
                'messages' => Message::count(),
                'blocks' => UserBlock::count(),
                'reports' => ChatReport::count(),
            ],
            'support' => [
                'open_tickets' => SupportTicket::whereIn('status', ['open', 'in_progress'])->count(),
            ],
            'contact' => [
                'unread' => ContactSubmission::where('status', 'unread')->count(),
            ],
        ]]);
    }

    // GET /api/v1/admin/stats/signups?days=30   (new members per day, days without signups show 0)
    public function signups(Request $request): JsonResponse
    {
        $request->validate(['days' => ['nullable', 'integer', 'min:1', 'max:365']]);

        $days = (int) $request->query('days', 30);
        $start = now()->subDays($days - 1)->startOfDay();

        $counts = Profile::query()
            ->where('created_at', '>=', $start)
            ->selectRaw('DATE(created_at) as day, count(*) as total')
            ->groupBy('day')
            ->pluck('total', 'day');

        $series = [];
        for ($i = 0; $i < $days; $i++) {
            $date = $start->copy()->addDays($i)->toDateString();
            $series[] = ['date' => $date, 'count' => (int) ($counts[$date] ?? 0)];
        }

        return response()->json(['data' => $series]);
    }
}
