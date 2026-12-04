<?php

use App\Http\Responses\ApiException;
use App\Models\Administrator;
use App\Models\User;
use App\Modules\Communities\ManageCommunity;
use App\Modules\Communities\Rooms\RoomChanged;
use App\Modules\Communities\Rooms\RoomMessages;
use App\Modules\Dating\Events\DatingInterestRecorded;
use App\Modules\Dating\Events\MutualDatingMatchCreated;
use App\Modules\Dating\ManageDating;
use App\Modules\Dating\ManageDatingInteractions;
use App\Modules\Identity\AdultEligibility;
use App\Modules\Messaging\ConversationChanged;
use App\Modules\Messaging\PrivateChatGames;
use App\Modules\Messaging\WriteConversations;
use App\Modules\Safety\Moderation\Cases;
use App\Modules\SocialGraph\SocialGraph;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestDatabase;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

try {
    if (! $app->environment('testing') || config('database.default') !== 'none') {
        throw new RuntimeException('Unexpected test environment');
    }

    TestDatabase::configure();
    TestDatabase::verified('auth_testing');
    DB::setDefaultConnection('auth_testing');
    if (in_array($argv[1], ['moderation-claim', 'moderation-suspend'], true)) {
        $admin = Administrator::query()->findOrFail((int) $argv[2]);
        echo "ready\n";
        flush();
        $service = $app->make(Cases::class);
        if ($argv[1] === 'moderation-claim') {
            $service->assign($admin, (int) $argv[3], $admin->id, claim: true);
            echo "claimed\n";
        } else {
            $service->decide($admin, (int) $argv[3], [
                'action' => 'suspend', 'reason' => 'safety_risk', 'operation' => (string) Str::uuid(),
            ]);
            echo "suspended\n";
        }
        exit;
    }
    $actor = User::query()->findOrFail((int) $argv[2]);
    $peerId = (int) $argv[3];
    $graph = $app->make(SocialGraph::class);
    echo "ready\n";
    flush();

    if ($argv[1] === 'moderation-declaration') {
        $app->make(AdultEligibility::class)->declare($actor, false, AdultEligibility::POLICY_VERSION);
        echo "declared\n";
    } elseif ($argv[1] === 'game-submit') {
        config(['messaging.enabled' => true, 'broadcasting.default' => 'null', 'queue.default' => 'sync']);
        $game = DB::table('private_chat_games')->where('conversation_id', $peerId)->value('id');
        $result = $app->make(PrivateChatGames::class)->command($actor, $peerId, $game, [
            'action' => 'submit', 'revision' => 1, 'round' => 1,
            'answer' => 0, 'prediction' => 0, 'request_id' => (string) Str::uuid(),
        ]);
        echo ($result['revealed'] ? 'revealed' : 'waiting')."\n";
    } elseif ($argv[1] === 'private-send') {
        config(['messaging.enabled' => true, 'broadcasting.default' => 'null', 'queue.default' => 'sync']);
        $events = 0;
        Event::listen(ConversationChanged::class, function (ConversationChanged $event) use (&$events): void {
            if (DB::transactionLevel() !== 0 || $event->broadcastWith() !== [] || $event->reason !== 'message_persisted') {
                throw new RuntimeException('Private message hint violated its commit or payload boundary');
            }
            $events++;
        });
        [, $status] = $app->make(WriteConversations::class)->send(
            $actor, $peerId, '2abc0000-1234-4742-9000-012345678901', 'Concurrent message',
        );
        if ($events !== ($status === 201 ? 1 : 0)) {
            throw new RuntimeException('Unexpected private messaging hint count');
        }
        echo $status."\n";
    } elseif ($argv[1] === 'room-send') {
        config(['community_rooms.enabled' => true, 'broadcasting.default' => 'null', 'queue.default' => 'sync']);
        $community = DB::table('community_rooms')->where('id', $peerId)->value('community_id');
        $events = 0;
        Event::listen(RoomChanged::class, function (RoomChanged $event) use (&$events): void {
            if (DB::transactionLevel() !== 0 || $event->broadcastWith() !== []) {
                throw new RuntimeException('Room hint did not honor the commit or payload boundary');
            }
            $events++;
        });
        [, $status] = $app->make(RoomMessages::class)->send($actor, $community, $peerId,
            '2abc0000-1234-4742-9000-012345678901', 'Concurrent fixture');
        if ($events !== ($status === 201 ? 1 : 0)) {
            throw new RuntimeException('Unexpected room hint count');
        }
        echo $status."\n";
    } elseif ($argv[1] === 'community-join') {
        echo $app->make(ManageCommunity::class)->join($actor, $peerId)['status']."\n";
    } elseif ($argv[1] === 'dating') {
        $app->make(ManageDating::class)->participation($actor, true);
        echo "opted_in\n";
    } elseif ($argv[1] === 'like') {
        $profileId = User::query()->findOrFail($peerId)->datingProfile()->value('id');
        $events = [];
        Event::listen([DatingInterestRecorded::class, MutualDatingMatchCreated::class], function (object $event) use (&$events): void {
            if (DB::transactionLevel() !== 0) {
                throw new RuntimeException('Dating event fired before commit');
            }
            $events[] = $event::class;
        });
        $status = $app->make(ManageDatingInteractions::class)->like($actor, $profileId)['status'];
        $expected = $status === 'matched'
            ? [DatingInterestRecorded::class, MutualDatingMatchCreated::class]
            : [DatingInterestRecorded::class];
        if ($events !== $expected) {
            throw new RuntimeException('Unexpected dating events');
        }
        echo $status."\n";
    } elseif (in_array($argv[1], ['block', 'block-like'], true)) {
        $graph->block($actor, $peerId);
        echo "blocked\n";
    } else {
        echo $graph->requestConnection($actor, $peerId)."\n";
    }
} catch (ApiException $exception) {
    echo $exception->errorCode."\n";
} catch (HttpExceptionInterface $exception) {
    echo 'http_'.$exception->getStatusCode()."\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'Graph worker failed ('.get_class($exception).").\n");
    exit(1);
}
