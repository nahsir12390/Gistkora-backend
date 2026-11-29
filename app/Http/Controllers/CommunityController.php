<?php

namespace App\Http\Controllers;

use App\Http\Responses\ApiResponse;
use App\Modules\Communities\CommunityAccess;
use App\Modules\Communities\CommunityModeration;
use App\Modules\Communities\ManageCommunity;
use App\Modules\Feed\FeedImages;
use App\Modules\Feed\FeedPage;
use App\Modules\Identity\EligibilityPolicy;
use App\Modules\Safety\ReportUser;
use App\Modules\SocialGraph\UserBlock;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class CommunityController
{
    public function __construct(
        private CommunityAccess $access,
        private ManageCommunity $communities,
        private CommunityModeration $moderation,
        private FeedPage $pager,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate(['search' => ['sometimes', 'required', 'string', 'max:80'], 'interest_id' => ['sometimes', 'integer', 'exists:interests,id']]);
        $viewer = $request->user()->id;
        $query = $this->access->visible($viewer)->where('communities.visibility', 'public')->select($this->fields());
        if (isset($input['search'])) {
            $query->whereRaw("communities.name LIKE ? ESCAPE '!'", [strtr($input['search'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%']);
        }
        if (isset($input['interest_id'])) {
            $query->where('communities.interest_id', $input['interest_id']);
        }
        $page = $this->page($request, $query, 'communities.id', 'communities:'.hash('sha256', json_encode($input, JSON_THROW_ON_ERROR)));
        $page['items'] = $page['items']->map($this->serialize(...))->all();

        return $this->json($page);
    }

    public function create(Request $request): JsonResponse
    {
        $id = $this->communities->create($request->user(), $this->validatedSettings($request, true));

        return $this->json($this->detail($request, $id), 201);
    }

    public function show(Request $request): JsonResponse
    {
        return $this->json($this->detail($request, $this->id($request)));
    }

    public function edit(Request $request): JsonResponse
    {
        $id = $this->id($request);
        $this->communities->edit($request->user(), $id, $this->validatedSettings($request, false));

        return $this->json($this->detail($request, $id));
    }

    public function join(Request $request): JsonResponse
    {
        return $this->json($this->communities->join($request->user(), $this->id($request)));
    }

    public function leave(Request $request): Response
    {
        $this->communities->leave($request->user(), $this->id($request));

        return response()->noContent();
    }

    public function membership(Request $request): JsonResponse
    {
        $row = $this->access->membership($this->id($request), $request->user()->id)->first(['status', 'role']);

        return $this->json(['status' => $row?->status ?? 'none', 'role' => $row?->status === 'active' ? $row->role : null]);
    }

    public function members(Request $request): JsonResponse
    {
        $this->access->requireVisible($request->user()->id, $this->id($request), true);

        return $this->memberPage($request, 'active');
    }

    public function requests(Request $request): JsonResponse
    {
        $this->moderation->moderator($request->user(), $this->id($request));

        return $this->memberPage($request, 'pending');
    }

    public function decide(Request $request): Response
    {
        $this->moderation->decide($request->user(), $this->id($request), (int) $request->route('membership'),
            $request->route('decision') === 'approve', $this->reason($request));

        return response()->noContent();
    }

    public function changeMember(Request $request): Response
    {
        $this->moderation->changeMember($request->user(), $this->id($request), (int) $request->route('member'),
            $request->route('action'), $this->reason($request));

        return response()->noContent();
    }

    public function moderateContent(Request $request): Response
    {
        $comment = $request->route('comment');
        $this->moderation->removeContent($request->user(), $this->id($request), (int) $request->route('post'),
            $comment === null ? null : (int) $comment, $this->reason($request));

        return response()->noContent();
    }

    public function report(Request $request): JsonResponse
    {
        $input = $request->validate(['reason' => ['required', 'string', Rule::in(ReportUser::REASONS)]]);
        $id = $this->id($request);
        $this->communities->locked($request->user(), $id, function () use ($request, $id, $input): void {
            $this->access->requireVisible($request->user()->id, $id);
            DB::table('community_reports')->upsert([[
                'community_id' => $id, 'reporter_id' => $request->user()->id, 'reason' => $input['reason'],
                'created_at' => now(), 'updated_at' => now(),
            ]], ['community_id', 'reporter_id', 'reason'], ['reason']);
        });

        return $this->json(['received' => true], 202);
    }

    public function cover(Request $request, FeedImages $images): StreamedResponse
    {
        $viewer = $request->user()->id;
        $id = $this->id($request);
        $key = $this->access->visible($viewer)->where('communities.id', $id)->value('communities.cover_key')
            ?? $this->ownSubmission($viewer, $id)->value('cover_key');

        return $images->response($key);
    }

    public function uploadCover(Request $request, FeedImages $images): JsonResponse
    {
        $input = $request->validate(['image' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:'.config('feed.image_kib'), 'dimensions:max_width=2048,max_height=2048']]);
        $id = $this->id($request);
        $this->communities->ownerChange($request->user(), $id, fn () => null);
        $new = $images->upload([$input['image']])[0]['object_key'];
        try {
            $old = $this->communities->ownerChange($request->user(), $id, function (object $row) use ($id, $new): ?string {
                DB::table('communities')->where('id', $id)->update(['cover_key' => $new, 'updated_at' => now()]);

                return $row->cover_key;
            });
        } catch (Throwable $error) {
            $images->remove([$new]);
            throw $error;
        }
        if ($old !== null) {
            $images->remove([$old]);
        }

        return $this->json($this->detail($request, $id));
    }

    public function deleteCover(Request $request, FeedImages $images): Response
    {
        $id = $this->id($request);
        $old = $this->communities->ownerChange($request->user(), $id, function (object $row) use ($id): ?string {
            DB::table('communities')->where('id', $id)->update(['cover_key' => null, 'updated_at' => now()]);

            return $row->cover_key;
        });
        if ($old !== null) {
            $images->remove([$old]);
        }

        return response()->noContent();
    }

    private function detail(Request $request, int $id): object
    {
        $viewer = $request->user()->id;
        $row = $this->access->visible($viewer)->where('communities.id', $id)->first($this->fields())
            ?? $this->ownSubmission($viewer, $id)->first($this->fields());
        abort_if($row === null, 404);

        return $this->serialize($row);
    }

    private function ownSubmission(int $viewer, int $id): Builder
    {
        return DB::table('communities')->where('id', $id)->where('owner_id', $viewer)->whereIn('status', ['pending', 'rejected']);
    }

    private function fields(): array
    {
        return ['communities.id', 'communities.name', 'communities.slug', 'communities.description', 'communities.visibility',
            'communities.membership_policy', 'communities.status', 'communities.interest_id', 'communities.cover_key', 'communities.activity_restricted'];
    }

    private function serialize(object $row): object
    {
        $row->cover_path = $row->cover_key === null ? null : '/api/v1/communities/'.$row->id.'/cover';
        $row->activity_restricted = (bool) $row->activity_restricted;
        unset($row->cover_key);

        return $row;
    }

    private function validatedSettings(Request $request, bool $create): array
    {
        if (is_string($request->input('slug'))) {
            $request->merge(['slug' => strtolower($request->input('slug'))]);
        }

        return $request->validate([
            'name' => [$create ? 'required' : 'sometimes', 'required', 'string', 'max:80'],
            'slug' => [$create ? 'required' : 'sometimes', 'required', 'string', 'max:80', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'interest_id' => ['sometimes', 'nullable', 'integer', 'exists:interests,id'],
            'visibility' => ['sometimes', 'required', 'in:public,private'],
            'membership_policy' => ['sometimes', 'required', 'in:open,approval'],
        ]);
    }

    private function memberPage(Request $request, string $status): JsonResponse
    {
        $id = $this->id($request);
        $query = DB::table('community_memberships')->where('community_id', $id)->where('status', $status)
            ->join('users as member_account', 'member_account.id', '=', 'community_memberships.user_id')
            ->select('community_memberships.id', 'community_memberships.user_id', 'community_memberships.role');
        EligibilityPolicy::filterAdultAccounts($query, 'member_account');
        UserBlock::excludePeers($query, $request->user()->id, 'community_memberships.user_id');

        return $this->json($this->page($request, $query, 'community_memberships.id', 'community:'.$id.':'.$status));
    }

    private function page(Request $request, Builder $query, string $column, string $scope): array
    {
        $input = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:40'], 'cursor' => ['sometimes', 'required', 'string', 'max:1024']]);

        return $this->pager->read($query, $column, $request->user()->id, $scope, (int) ($input['per_page'] ?? 20), $input['cursor'] ?? null);
    }

    private function id(Request $request): int
    {
        return (int) $request->route('community');
    }

    private function reason(Request $request): string
    {
        return $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];
    }

    private function json(mixed $data, int $status = 200): JsonResponse
    {
        return ApiResponse::success($data, $status)->header('Cache-Control', 'no-store');
    }
}
