<?php

use App\Http\Controllers\Api\V1\Admin\AdminActivityController;
use App\Http\Controllers\Api\V1\Admin\AdminAuditLogController;
use App\Http\Controllers\Api\V1\Admin\AdminChatController;
use App\Http\Controllers\Api\V1\Admin\AdminInterestController;
use App\Http\Controllers\Api\V1\Admin\AdminModerationController;
use App\Http\Controllers\Api\V1\Admin\AdminNotificationController;
use App\Http\Controllers\Api\V1\Admin\AdminStatsController;
use App\Http\Controllers\Api\V1\Admin\AdminSupportTicketController;
use App\Http\Controllers\Api\V1\Admin\AdminUserController;
use App\Http\Controllers\Api\V1\Admin\AdminProfileController;
use App\Http\Controllers\Api\V1\Admin\AdminUserQuotaController;
use App\Http\Controllers\Api\V1\Auth\AuthController;
use App\Http\Controllers\Api\V1\Auth\VerifyEmailController;
use App\Http\Controllers\Api\V1\BlockController;
use App\Http\Controllers\Api\V1\BlogAuthorController;
use App\Http\Controllers\Api\V1\BlogController;
use App\Http\Controllers\Api\V1\ChatReportController;
use App\Http\Controllers\Api\V1\ContactSubmissionController;
use App\Http\Controllers\Api\V1\ConversationController;
use App\Http\Controllers\Api\V1\FaqController;
use App\Http\Controllers\Api\V1\IgnoredProfileController;
use App\Http\Controllers\Api\V1\InterestController;
use App\Http\Controllers\Api\V1\MessageController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PlanController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\ProfileViewController;
use App\Http\Controllers\Api\V1\ShortlistController;
use App\Http\Controllers\Api\V1\SuccessStoryController;
use App\Http\Controllers\Api\V1\SupportTicketController;
use App\Http\Controllers\Api\V1\UserQuotaController;
use App\Http\Middleware\EnsureAccountActive;
use App\Http\Middleware\EnsureRole;
use Illuminate\Support\Facades\Route;


// Tries per minute per IP on register and login: 5 unless AUTH_RATE_LIMIT in .env says otherwise
$authLimit = 'throttle:' . (int) config('rishtahub.auth_attempts', 5) . ',1';

Route::prefix('v1')->group(function () use ($authLimit) {

    // ---------------------------------------------------------------
    // Auth (register and login are rate limited by AUTH_RATE_LIMIT, 5 per minute by default)
    // ---------------------------------------------------------------
    Route::prefix('auth')->group(function () use ($authLimit) {
        Route::post('register', [AuthController::class, 'register'])->middleware($authLimit);
        Route::post('login', [AuthController::class, 'login'])->middleware($authLimit);
        Route::post('email/resend', [AuthController::class, 'resendVerification'])->middleware('throttle:6,1');
        Route::get('email/verify/{id}/{hash}', VerifyEmailController::class)
            ->middleware(['signed', 'throttle:6,1'])
            ->name('verification.verify');
    });

    // ---------------------------------------------------------------
    // Public content (no login)
    // ---------------------------------------------------------------
    Route::apiResource('plans', PlanController::class)->only(['index', 'show'])
        ->parameters(['plans' => 'plan']);
    Route::apiResource('blogs', BlogController::class)->only(['index', 'show'])
        ->parameters(['blogs' => 'blog']);
    Route::apiResource('success-stories', SuccessStoryController::class)->only(['index', 'show'])
        ->parameters(['success-stories' => 'story']);
    Route::apiResource('faqs', FaqController::class)->only(['index', 'show'])
        ->parameters(['faqs' => 'faq']);
    Route::post('contact-submissions', [ContactSubmissionController::class, 'store'])
        ->middleware('throttle:10,1,contact')
        ->name('contact-submissions.store');

    // ---------------------------------------------------------------
    // Private routes: valid token, account not blocked, 60 requests per minute
    // ---------------------------------------------------------------
    Route::middleware(['auth:sanctum', EnsureAccountActive::class, 'throttle:60,1'])->group(function () {
        Route::get('auth/me', [AuthController::class, 'me']);
        Route::post('auth/logout', [AuthController::class, 'logout']);

        // Profiles ("me" routes come before {profile})
        Route::get('profiles', [ProfileController::class, 'index']);
        Route::get('profiles/me', [ProfileController::class, 'showMe']);
        Route::match(['put', 'patch'], 'profiles/me', [ProfileController::class, 'updateMe']);
        Route::patch('profiles/me/plan', [ProfileController::class, 'changePlan']);
        Route::get('profiles/{profile}', [ProfileController::class, 'show']);

        // My lists and activity
        Route::get('shortlists', [ShortlistController::class, 'index']);
        Route::post('shortlists', [ShortlistController::class, 'store']);
        Route::delete('shortlists/{target}', [ShortlistController::class, 'destroy']);

        Route::get('ignored-profiles', [IgnoredProfileController::class, 'index']);
        Route::post('ignored-profiles', [IgnoredProfileController::class, 'store']);
        Route::delete('ignored-profiles/{target}', [IgnoredProfileController::class, 'destroy']);

        Route::get('profile-views', [ProfileViewController::class, 'index']);
        Route::post('profile-views', [ProfileViewController::class, 'store']);

        // Interests ("sent", "received" and "with" come before {interest})
        Route::get('interests/sent', [InterestController::class, 'sent']);
        Route::get('interests/received', [InterestController::class, 'received']);
        Route::get('interests/with/{profile}', [InterestController::class, 'between']);
        Route::post('interests', [InterestController::class, 'store']);
        Route::match(['put', 'patch'], 'interests/{interest}', [InterestController::class, 'respond']);
        Route::delete('interests/{interest}', [InterestController::class, 'withdraw']);

        // Chat (sending is limited to 30 messages per minute)
        Route::get('chatable-members', [ConversationController::class, 'chatableMembers']);
        Route::get('conversations', [ConversationController::class, 'index']);
        Route::post('conversations', [ConversationController::class, 'open']);
        Route::get('conversations/{conversation}/messages', [MessageController::class, 'index']);
        Route::post('conversations/{conversation}/messages', [MessageController::class, 'store'])->middleware('throttle:30,1,chat');
        Route::post('conversations/{conversation}/read', [MessageController::class, 'markRead']);
        Route::get('messages/unread', [ConversationController::class, 'unreadMessages']);

        Route::get('blocks', [BlockController::class, 'index']);
        Route::post('blocks', [BlockController::class, 'store']);
        Route::delete('blocks/{blocked}', [BlockController::class, 'destroy']);

        Route::get('chat-reports', [ChatReportController::class, 'index']);
        Route::post('chat-reports', [ChatReportController::class, 'store']);

        // Support tickets (opening a ticket is limited to 10 per minute) and announcements
        Route::get('support-tickets', [SupportTicketController::class, 'index']);
        Route::post('support-tickets', [SupportTicketController::class, 'store'])->middleware('throttle:10,1,tickets');
        Route::get('support-tickets/{ticket}', [SupportTicketController::class, 'show']);
        Route::match(['put', 'patch'], 'support-tickets/{ticket}', [SupportTicketController::class, 'update']);
        Route::get('notifications', [NotificationController::class, 'index']);

        Route::get('user-quota', [UserQuotaController::class, 'show']);

        // -----------------------------------------------------------
        // Admin only (full control): /api/v1/admin/...
        // -----------------------------------------------------------
        Route::middleware(EnsureRole::class . ':admin')->prefix('admin')->name('admin.')->group(function () {
            Route::get('ping', fn () => response()->json(['message' => 'admin ok']))->name('ping');

            Route::apiResource('plans', PlanController::class)
                ->parameters(['plans' => 'plan']);
            Route::apiResource('blogs', BlogController::class)
                ->parameters(['blogs' => 'blog']);
            Route::apiResource('blog-authors', BlogAuthorController::class)
                ->parameters(['blog-authors' => 'author']);
            Route::apiResource('success-stories', SuccessStoryController::class)
                ->parameters(['success-stories' => 'story']);
            Route::apiResource('faqs', FaqController::class)
                ->parameters(['faqs' => 'faq']);
            Route::apiResource('contact-submissions', ContactSubmissionController::class)
                ->only(['index', 'show', 'update', 'destroy'])
                ->parameters(['contact-submissions' => 'submission']);

            Route::get('profiles', [AdminProfileController::class, 'index'])->name('profiles.index');
            Route::get('profiles/{profile}', [AdminProfileController::class, 'show'])->name('profiles.show');
            Route::match(['put', 'patch'], 'profiles/{profile}', [AdminProfileController::class, 'update'])->name('profiles.update');

            Route::get('user-quota', [AdminUserQuotaController::class, 'index'])->name('user-quota.index');
            Route::get('user-quota/{user}', [AdminUserQuotaController::class, 'show'])->name('user-quota.show');
            Route::match(['put', 'patch'], 'user-quota/{user}', [AdminUserQuotaController::class, 'update'])->name('user-quota.update');

            Route::get('interests', [AdminInterestController::class, 'index'])->name('interests.index');
            Route::get('interests/{interest}', [AdminInterestController::class, 'show'])->name('interests.show');
            Route::match(['put', 'patch'], 'interests/{interest}', [AdminInterestController::class, 'update'])->name('interests.update');
            Route::delete('interests/{interest}', [AdminInterestController::class, 'destroy'])->name('interests.destroy');

            Route::get('conversations', [AdminChatController::class, 'conversations'])->name('conversations.index');
            Route::get('conversations/{conversation}/messages', [AdminChatController::class, 'messages'])->name('conversations.messages');
            Route::delete('messages/{message}', [AdminChatController::class, 'destroyMessage'])->name('messages.destroy');

            Route::get('chat-reports', [AdminModerationController::class, 'reports'])->name('chat-reports.index');
            Route::get('chat-reports/{report}', [AdminModerationController::class, 'showReport'])->name('chat-reports.show');
            Route::delete('chat-reports/{report}', [AdminModerationController::class, 'destroyReport'])->name('chat-reports.destroy');
            Route::get('user-blocks', [AdminModerationController::class, 'blocks'])->name('user-blocks.index');
            Route::delete('user-blocks/{block}', [AdminModerationController::class, 'destroyBlock'])->name('user-blocks.destroy');

            Route::apiResource('support-tickets', AdminSupportTicketController::class)
                ->only(['index', 'show', 'update', 'destroy'])
                ->parameters(['support-tickets' => 'ticket']);
            Route::apiResource('notifications', AdminNotificationController::class)
                ->parameters(['notifications' => 'notification']);
            Route::apiResource('audit-logs', AdminAuditLogController::class)
                ->only(['index', 'show'])
                ->parameters(['audit-logs' => 'log']);
            Route::apiResource('users', AdminUserController::class)
                ->only(['index', 'show', 'store', 'update'])
                ->parameters(['users' => 'user']);
            Route::get('stats/overview', [AdminStatsController::class, 'overview'])->name('stats.overview');
            Route::get('stats/signups', [AdminStatsController::class, 'signups'])->name('stats.signups');

            Route::get('profile-views', [AdminActivityController::class, 'profileViews'])->name('profile-views.index');
            Route::get('shortlists', [AdminActivityController::class, 'shortlists'])->name('shortlists.index');
            Route::get('ignored-profiles', [AdminActivityController::class, 'ignoredProfiles'])->name('ignored-profiles.index');
        });
    });
});

// Profile photos: avatar and gallery
require __DIR__ . '/photos.php';