<?php

namespace App\Http\Controllers;

use App\Http\Responses\ApiResponse;
use App\Modules\Feed\FeedPage;
use App\Modules\Notifications\NotificationInbox;
use App\Modules\Notifications\NotificationPreferences;
use App\Modules\Notifications\PushDevices;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\PersonalAccessToken;

final class NotificationController
{
    public function __construct(private NotificationInbox $inbox, private NotificationPreferences $settings, private PushDevices $registry) {}

    public function index(Request $request, FeedPage $pages): JsonResponse
    {
        $viewer = $this->viewer($request);
        $input = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'cursor' => ['sometimes', 'required', 'string', 'max:1024'],
            'view' => ['sometimes', Rule::in(['activity'])],
            'filter' => ['sometimes', Rule::prohibitedIf($request->input('view') !== 'activity'), Rule::in(['all', 'connections', 'dating', 'games'])],
        ]);
        $activity = ($input['view'] ?? null) === 'activity';
        $filter = $input['filter'] ?? 'all';
        $page = $pages->read(
            $activity ? $this->inbox->activity($viewer, $filter) : $this->inbox->items($viewer),
            $activity ? 'activity.id' : 'notice.id',
            $viewer, $activity ? 'activity:'.$filter : 'notifications',
            (int) ($input['per_page'] ?? 30), $input['cursor'] ?? null,
        );
        $page['items'] = $page['items']->map($activity ? $this->inbox->presentActivity(...) : $this->inbox->present(...))->values();

        return $this->json($page);
    }

    public function show(Request $request): JsonResponse
    {
        $row = $this->inbox->items($this->viewer($request))->where('notice.id', $request->route('notification'))->first();
        abort_if($row === null, 404);

        return $this->json($this->inbox->present($row));
    }

    public function unread(Request $request): JsonResponse
    {
        return $this->json(['count' => $this->inbox->visible($this->viewer($request))->whereNull('notice.read_at')->count()]);
    }

    public function read(Request $request): JsonResponse
    {
        $this->inbox->visible($this->viewer($request))->where('notice.id', $request->route('notification'))
            ->whereNull('notice.read_at')->update(['read_at' => now()]);

        return $this->show($request);
    }

    public function readAll(Request $request): JsonResponse
    {
        return $this->json(['updated' => $this->inbox->visible($this->viewer($request))->whereNull('notice.read_at')->update(['read_at' => now()])]);
    }

    public function preferences(Request $request): JsonResponse
    {
        return $this->json($this->settings->get($this->viewer($request)));
    }

    public function savePreferences(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $rules = array_fill_keys(array_keys(NotificationPreferences::DEFAULTS), ['sometimes', 'required', 'boolean:strict']);

        return $this->json($this->settings->save($viewer, $request->validate($rules)));
    }

    public function devices(Request $request): JsonResponse
    {
        abort_unless(config('communications.push_enabled'), 404);

        return $this->json($this->registry->owned($request->user()->id)->latest('last_active_at')->get(['device_id', 'platform', 'last_active_at']));
    }

    public function register(Request $request): JsonResponse
    {
        abort_unless(config('communications.push_enabled'), 404);
        $token = $request->user()->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken, 401);
        $input = $request->validate([
            'device_id' => ['required', 'uuid'],
            'platform' => ['required', 'in:android,ios'],
            'registration_token' => ['required', 'string', 'min:16', 'max:4096', 'regex:/\A[A-Za-z0-9_:\-.]+\z/'],
        ]);

        return $this->json($this->registry->register($request->user(), $token->id, strtolower($input['device_id']), $input['platform'], $input['registration_token']));
    }

    public function remove(Request $request): Response
    {
        abort_unless(config('communications.push_enabled'), 404);
        $this->registry->owned($request->user()->id)->where('device_id', strtolower($request->route('device')))->delete();

        return response()->noContent();
    }

    private function viewer(Request $request): int
    {
        abort_unless(config('communications.notifications_enabled'), 404);

        return $request->user()->id;
    }

    private function json(mixed $data): JsonResponse
    {
        return ApiResponse::success($data)->header('Cache-Control', 'no-store');
    }
}
