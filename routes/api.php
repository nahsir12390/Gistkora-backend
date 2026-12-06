<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\CommunityController;
use App\Http\Controllers\CommunityRoomController;
use App\Http\Controllers\DatingController;
use App\Http\Controllers\DatingDiscoveryController;
use App\Http\Controllers\DatingInteractionController;
use App\Http\Controllers\DatingPhotoController;
use App\Http\Controllers\FeedController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PrivateMessagingController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RoomBroadcastAuthController;
use App\Http\Controllers\SafetyAccountController;
use App\Http\Controllers\SafetyController;
use App\Http\Controllers\SocialGraphController;
use App\Http\Middleware\CommunityRoomsEnabled;
use App\Http\Middleware\DatingDiscoveryEnabled;
use App\Http\Middleware\DatingMatchingEnabled;
use App\Http\Middleware\PrivateMessagingEnabled;
use App\Http\Middleware\RestrictMobileSession;
use App\Http\Responses\ApiResponse;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    $response = ApiResponse::success(['status' => 'ok']);
    $revision = getenv('RENDER_GIT_COMMIT');
    if (is_string($revision) && preg_match('/\A[a-f0-9]{40}\z/', $revision)) {
        $response->header('X-GistKora-Revision', $revision);
    }

    return $response;
})->name('api.v1.health');

Route::post('/auth/google', [AccountController::class, 'google'])->middleware('throttle:google-sign-in');

Route::middleware(['auth:sanctum', 'throttle:account', RestrictMobileSession::class])->group(function () {
    Route::post('/auth/logout', [AccountController::class, 'logout'])->name('safety.logout');
    Route::prefix('/me/safety')->name('safety.')->controller(SafetyAccountController::class)->group(function () {
        Route::get('/status', 'status')->name('status');
        Route::get('/notices', 'notices')->name('notices');
        Route::get('/decisions', 'decisions')->name('decisions');
        Route::get('/appeals', 'index')->name('appeals');
        Route::post('/appeals', 'submit')->name('submit');
        Route::get('/appeals/{appeal}', 'show')->where('appeal', '[1-9][0-9]{0,17}')->name('show');
    });

    Route::middleware([DatingDiscoveryEnabled::class, 'can:access-adult-features', 'throttle:dating-photo'])->get('/dating/discover/{candidate}/photo', [DatingPhotoController::class, 'candidate'])->whereNumber('candidate');
    Route::middleware('can:access-adult-features')->group(function () {
        Route::get('/me/dating/photo', [DatingPhotoController::class, 'own']);
        Route::post('/me/dating/photo', [DatingPhotoController::class, 'upload'])->middleware('throttle:feed-write');
        Route::delete('/me/dating/photo', [DatingPhotoController::class, 'delete'])->middleware('throttle:feed-write');
    });

    Route::middleware([DatingDiscoveryEnabled::class, 'throttle:dating-discovery'])
        ->controller(DatingDiscoveryController::class)->group(function () {
            Route::get('/dating/discover', 'index');
            Route::post('/dating/discover/{candidate}/report', 'report')->whereNumber('candidate')->middleware('throttle:user-report');
            Route::put('/dating/discover/{candidate}/block', 'block')->whereNumber('candidate');
            Route::get('/dating/discover/{candidate}', 'show')->where('candidate', '[1-9][0-9]{0,18}');
        });

    Route::get('/me/dating/{context}/{candidate}/photo', [DatingPhotoController::class, 'activity'])
        ->whereIn('context', ['likes', 'matches'])->whereNumber('candidate')
        ->middleware([DatingMatchingEnabled::class, 'can:access-adult-features', 'throttle:dating-photo']);

    Route::middleware([DatingMatchingEnabled::class, 'can:access-adult-features', 'throttle:dating-matching'])
        ->controller(DatingInteractionController::class)->group(function () {
            Route::post('/dating/interactions/like', 'like');
            Route::post('/dating/interactions/pass', 'pass');
            Route::delete('/dating/interactions/{candidate}', 'withdraw')->where('candidate', '[1-9][0-9]{0,17}');
            Route::get('/me/dating/likes', 'likes');
            Route::get('/me/dating/matches', 'matches');
        });
    Route::get('/me/dating/matches/manage', [DatingInteractionController::class, 'manage'])
        ->middleware('throttle:dating-matching')->name('safety.manage-matches');
    Route::delete('/me/dating/matches/{match}', [DatingInteractionController::class, 'unmatch'])
        ->where('match', '[1-9][0-9]{0,17}')->middleware('throttle:dating-matching')->name('safety.unmatch');

    Route::middleware('can:use-safety')->group(function () {
        Route::get('/me/status', [AccountController::class, 'status']);
        Route::get('/me/eligibility', [AccountController::class, 'eligibility']);
        Route::put('/me/eligibility/declaration', [AccountController::class, 'declareEligibility'])->middleware('throttle:age-declaration');
        Route::get('/me/blocks', [SocialGraphController::class, 'blocks']);
        Route::put('/users/{peer}/block', [SocialGraphController::class, 'block'])->whereNumber('peer');
        Route::delete('/users/{peer}/block', [SocialGraphController::class, 'unblock'])->whereNumber('peer');
        Route::post('/me/reports', [SafetyController::class, 'report'])->middleware('throttle:user-report');
    });

    Route::middleware('can:use-account')->group(function () {
        Route::get('/me', [AccountController::class, 'show']);
        Route::get('/me/onboarding', [AccountController::class, 'onboarding']);
        Route::get('/me/profile', [ProfileController::class, 'show']);
        Route::patch('/me/profile', [ProfileController::class, 'update']);
        Route::get('/me/profile/photo', [ProfileController::class, 'ownPhoto']);
        Route::post('/me/profile/photo', [ProfileController::class, 'uploadPhoto']);
        Route::delete('/me/profile/photo', [ProfileController::class, 'deletePhoto']);
        Route::get('/interests', [ProfileController::class, 'catalog']);
        Route::put('/me/interests', [ProfileController::class, 'updateInterests']);
        Route::prefix('/me/dating')->controller(DatingController::class)->group(function () {
            Route::get('/status', 'status');
            Route::get('/discovery-settings', 'status');
            Route::put('/participation', 'participation');
            Route::put('/pause', 'pause');
            Route::get('/profile', 'profile');
            Route::patch('/profile', 'updateProfile');
            Route::delete('/profile', 'deleteProfile');
            Route::get('/preferences', 'preferences');
            Route::put('/preferences', 'updatePreferences');
            Route::get('/intentions', 'intentions');
        });

        Route::prefix('/users/{peer}')->whereNumber('peer')->controller(SocialGraphController::class)->group(function () {
            Route::put('/follow', 'follow');
            Route::delete('/follow', 'unfollow');
            Route::put('/connection', 'requestConnection')->middleware('throttle:connection-request');
            Route::post('/connection/report', 'reportIntroduction')->middleware('throttle:user-report');
            Route::post('/connection/{action}', 'respondToConnection')->whereIn('action', ['accept', 'reject', 'cancel']);
            Route::delete('/connection', 'removeConnection');
            Route::get('/relationship', 'status');
        });

        Route::middleware('can:access-adult-features')->controller(SocialGraphController::class)->group(function () {
            Route::get('/me/network-summary', 'summary');
            Route::get('/me/followers', 'followers');
            Route::get('/me/following', 'following');
            Route::get('/me/connections', 'connections');
        });
    });

    Route::middleware('can:access-adult-features')->group(function () {
        Route::get('/me/connections/{peer}/profile', [ProfileController::class, 'connectionShow'])->where('peer', '[1-9][0-9]{0,17}');
        Route::get('/people', [ProfileController::class, 'people']);
        Route::get('/profiles/{username}', [ProfileController::class, 'publicShow'])->where('username', '[A-Za-z0-9_]{3,24}');
        Route::get('/profiles/{username}/photo', [ProfileController::class, 'publicPhoto'])->where('username', '[A-Za-z0-9_]{3,24}');
    });

    $id = '[1-9][0-9]{0,17}';
    Route::middleware('can:use-account')->prefix('/me')->controller(NotificationController::class)->group(function () use ($id): void {
        Route::get('/notifications', 'index');
        Route::get('/notifications/unread-count', 'unread');
        Route::put('/notifications/read-all', 'readAll');
        Route::get('/notifications/{notification}', 'show')->where('notification', $id);
        Route::put('/notifications/{notification}/read', 'read')->where('notification', $id);
        Route::get('/notification-preferences', 'preferences');
        Route::put('/notification-preferences', 'savePreferences');
        Route::get('/devices', 'devices');
        Route::post('/devices', 'register')->middleware('throttle:device-write');
        Route::delete('/devices/{device}', 'remove')->whereUuid('device')->middleware('throttle:device-write');
    });
    Route::middleware(PrivateMessagingEnabled::class)->controller(PrivateMessagingController::class)->group(function () use ($id): void {
        Route::post('/conversations/{conversation}/messages/{message}/report', 'report')
            ->where(['conversation' => $id, 'message' => $id])->middleware(['can:use-safety', 'throttle:user-report']);
        Route::middleware('can:access-adult-features')->group(function () use ($id): void {
            Route::get('/me/conversations', 'index');
            Route::get('/me/chat-share-targets', 'shareTargets');
            Route::post('/conversations', 'start')->middleware('throttle:messaging-write');
            Route::post('/messaging/broadcasting/auth', 'authorizeChannel')->middleware('throttle:messaging-channel');
            Route::prefix('/conversations/{conversation}')->where(['conversation' => $id])->group(function () use ($id): void {
                Route::get('/', 'show');
                Route::get('/messages', 'history');
                Route::get('/topics', 'topics');
                Route::get('/saved-gists', 'savedGists');
                Route::get('/share-communities', 'shareCommunities');
                Route::get('/games', 'game');
                Route::post('/typing', 'typing')->middleware('throttle:messaging-typing');
                Route::post('/messages/voice', 'sendVoice')->middleware('throttle:voice-upload');
                Route::get('/messages/{message}/audio', 'audio')->where('message', $id);
                Route::middleware('throttle:messaging-write')->group(function () use ($id): void {
                    Route::post('/messages', 'send');
                    Route::post('/topics', 'shareTopic');
                    Route::post('/shared-gists', 'shareGist');
                    Route::post('/games', 'inviteGame');
                    Route::post('/games/{game}/actions', 'gameCommand')->where('game', $id);
                    Route::put('/saved-gists/messages/{message}', 'saveGist')->where('message', $id);
                    Route::delete('/saved-gists/{item}', 'removeSavedGist')->where('item', $id);
                    Route::delete('/', 'clear');
                    Route::delete('/messages/{message}', 'delete')->where('message', $id);
                    Route::put('/delivered', 'receipt')->defaults('receipt', 'delivered');
                    Route::put('/read', 'receipt')->defaults('receipt', 'read');
                    Route::put('/archive', 'preference')->defaults('preference', 'archive');
                    Route::put('/mute', 'preference')->defaults('preference', 'mute');
                });
            });
        });
    });
    Route::middleware([CommunityRoomsEnabled::class, 'can:access-adult-features'])->group(function () use ($id): void {
        Route::post('/community-rooms/broadcasting/auth', RoomBroadcastAuthController::class)->middleware('throttle:room-channel');
        Route::prefix('/communities/{community}/rooms')->where(['community' => $id])
            ->controller(CommunityRoomController::class)->group(function () use ($id): void {
                Route::get('/', 'rooms');
                Route::get('/{room}/messages', 'history')->where('room', $id);
                Route::post('/{room}/messages', 'send')->where('room', $id)->middleware('throttle:room-write');
                Route::prefix('/{room}/messages/{message}')->where(['room' => $id, 'message' => $id])->group(function (): void {
                    Route::delete('/', 'delete')->middleware('throttle:room-write');
                    Route::post('/moderate', 'moderate')->middleware('throttle:room-write');
                    Route::post('/report', 'report')->middleware('throttle:user-report');
                });
            });
    });
    $contentRoutes = function () use ($id): void {
        Route::post('/posts', 'create')->middleware('throttle:feed-write');
        Route::prefix('/posts/{post}')->where(['post' => $id])->group(function () use ($id) {
            Route::get('/', 'show');
            Route::get('/media/{media}', 'media')->where('media', $id);
            Route::get('/comments', 'comments');
            Route::middleware('throttle:feed-write')->group(function () {
                Route::patch('/', 'edit');
                Route::delete('/', 'delete');
                Route::post('/like', 'like');
                Route::delete('/like', 'unlike');
                Route::post('/comments', 'addComment');
            });
            Route::post('/report', 'reportPost')->middleware('throttle:user-report');
        });
        Route::prefix('/comments/{comment}')->where(['comment' => $id])->group(function () {
            Route::patch('/', 'editComment')->middleware('throttle:feed-write');
            Route::delete('/', 'deleteComment')->middleware('throttle:feed-write');
            Route::post('/report', 'reportComment')->middleware('throttle:user-report');
        });
    };

    Route::middleware('can:access-adult-features')->group(function () use ($id, $contentRoutes): void {
        Route::controller(FeedController::class)->group(function () use ($contentRoutes): void {
            Route::get('/feed', 'feed');
            Route::get('/me/posts', 'ownPosts');
            Route::get('/profiles/{username}/posts', 'userPosts')->where('username', '[A-Za-z0-9_]{3,24}');
            $contentRoutes();
        });

        Route::controller(CommunityController::class)->group(function () use ($id): void {
            Route::get('/communities', 'index');
            Route::post('/communities', 'create')->middleware('throttle:feed-write');
            Route::prefix('/communities/{community}')->where(['community' => $id])->group(function () use ($id): void {
                Route::get('/', 'show');
                Route::get('/cover', 'cover');
                Route::get('/membership', 'membership');
                Route::get('/members', 'members');
                Route::get('/membership-requests', 'requests');
                Route::post('/report', 'report')->middleware('throttle:user-report');
                Route::middleware('throttle:feed-write')->group(function () use ($id): void {
                    Route::patch('/', 'edit');
                    Route::post('/cover', 'uploadCover');
                    Route::delete('/cover', 'deleteCover');
                    Route::post('/join', 'join');
                    Route::post('/leave', 'leave');
                    Route::post('/membership-requests/{membership}/{decision}', 'decide')
                        ->where('membership', $id)->whereIn('decision', ['approve', 'reject']);
                    Route::post('/members/{member}/{action}', 'changeMember')
                        ->where('member', $id)->whereIn('action', ['promote', 'demote', 'remove']);
                    Route::post('/posts/{post}/moderate', 'moderateContent')->where('post', $id);
                    Route::post('/posts/{post}/comments/{comment}/moderate', 'moderateContent')->where(['post' => $id, 'comment' => $id]);
                });
            });
        });

        Route::prefix('/communities/{community}')->where(['community' => $id])->controller(FeedController::class)
            ->group(function () use ($contentRoutes): void {
                Route::get('/posts', 'communityPosts');
                $contentRoutes();
            });
    });
});
