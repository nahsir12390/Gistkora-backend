<?php

namespace App\Http\Controllers;

use App\Http\Responses\ApiResponse;
use App\Modules\Communities\CommunityAccess;
use App\Modules\Feed\FeedImages;
use App\Modules\Feed\ReadFeed;
use App\Modules\Feed\WriteFeed;
use App\Modules\Profiles\ManageProfile;
use App\Modules\Safety\ReportUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class FeedController
{
    public function __construct(private ReadFeed $reader, private WriteFeed $writer) {}

    public function feed(Request $request): JsonResponse
    {
        $filter = $request->validate(['scope' => ['sometimes', Rule::in(['all', 'following'])]]);
        [$size, $cursor] = $this->pagination($request);

        $page = $this->reader->page($request->user()->id, $size, $cursor, following: ($filter['scope'] ?? null) === 'following');
        $page['limits'] = ['body' => config('feed.body_max'), 'comment' => config('feed.comment_max'),
            'image_count' => config('feed.image_count'), 'image_kib' => config('feed.image_kib')];

        return $this->json($page);
    }

    public function userPosts(Request $request, string $username, ManageProfile $profiles): JsonResponse
    {
        $viewer = $request->user();
        $profile = $profiles->publicProfile($viewer, $username);
        [$size, $cursor] = $this->pagination($request);

        return $this->json($this->reader->page($viewer->id, $size, $cursor, $profile->user_id));
    }

    public function communityPosts(Request $request, CommunityAccess $access): JsonResponse
    {
        $community = $this->community($request);
        $viewer = $request->user()->id;
        $access->requireVisible($viewer, $community);
        [$size, $cursor] = $this->pagination($request);

        return $this->json($this->reader->page($viewer, $size, $cursor, community: $community));
    }

    private function community(Request $request): ?int
    {
        return $request->route('community') === null ? null : (int) $request->route('community');
    }

    public function ownPosts(Request $request): JsonResponse
    {
        [$size, $cursor] = $this->pagination($request);

        return $this->json($this->reader->page($request->user()->id, $size, $cursor, $request->user()->id));
    }

    public function show(Request $request): JsonResponse
    {
        return $this->json($this->reader->post($request->user()->id, (int) $request->route('post'), $this->community($request)));
    }

    public function create(Request $request): JsonResponse
    {
        $input = $request->validate([...$this->postRules($request), 'submission_id' => ['sometimes', 'required', 'uuid']]);

        return $this->json($this->writer->create($request->user(), $input, $input['images'] ?? [], $this->community($request)), 201);
    }

    public function edit(Request $request): JsonResponse
    {
        $input = $request->validate([...$this->postRules($request), 'replace_images' => ['sometimes', 'boolean'], 'edit_images' => ['sometimes', 'boolean'], 'remove_image_ids' => ['sometimes', 'array', 'list', 'max:'.config('feed.image_count')], 'remove_image_ids.*' => ['integer', 'distinct', 'min:1']]);
        if ($input['edit_images'] ?? false) {
            $input['remove_image_ids'] ??= [];
        }
        $replace = (bool) ($input['replace_images'] ?? false);
        $files = $input['images'] ?? [];
        if ($replace && array_key_exists('remove_image_ids', $input)) {
            throw ValidationException::withMessages(['remove_image_ids' => 'Choose either replacement or selective editing.']);
        }
        if ($files !== [] && ! $replace && ! array_key_exists('remove_image_ids', $input)) {
            throw ValidationException::withMessages(['replace_images' => 'Confirm that you want to replace the existing images.']);
        }

        return $this->json($this->writer->edit($request->user(), (int) $request->route('post'), $input, $replace, $files, $this->community($request)));
    }

    public function delete(Request $request): Response
    {
        $this->writer->delete($request->user(), (int) $request->route('post'), $this->community($request));

        return response()->noContent();
    }

    public function media(Request $request, FeedImages $images): StreamedResponse
    {
        $key = $this->reader->media($request->user()->id, (int) $request->route('post'), (int) $request->route('media'), $this->community($request));

        return $images->response($key);
    }

    public function like(Request $request): JsonResponse
    {
        return $this->json($this->writer->like($request->user(), (int) $request->route('post'), true, $this->community($request)));
    }

    public function unlike(Request $request): JsonResponse
    {
        return $this->json($this->writer->like($request->user(), (int) $request->route('post'), false, $this->community($request)));
    }

    public function comments(Request $request): JsonResponse
    {
        [$size, $cursor] = $this->pagination($request);

        return $this->json($this->reader->commentPage($request->user()->id, (int) $request->route('post'), $size, $cursor, $this->community($request)));
    }

    public function addComment(Request $request): JsonResponse
    {
        $input = $request->validate(['reply_to_comment_id' => ['sometimes', 'required', 'integer', 'min:1']]);

        return $this->json($this->writer->addComment(
            $request->user(), (int) $request->route('post'), $this->commentBody($request), $this->community($request),
            isset($input['reply_to_comment_id']) ? (int) $input['reply_to_comment_id'] : null,
        ), 201);
    }

    public function editComment(Request $request): JsonResponse
    {
        return $this->json($this->writer->updateComment($request->user(), (int) $request->route('comment'), $this->commentBody($request), $this->community($request)));
    }

    public function deleteComment(Request $request): JsonResponse
    {
        return $this->json($this->writer->updateComment($request->user(), (int) $request->route('comment'), null, $this->community($request)));
    }

    public function reportPost(Request $request): JsonResponse
    {
        $this->writer->report($request->user(), (int) $request->route('post'), null, $this->reason($request), $this->community($request));

        return $this->json(['received' => true], 202);
    }

    public function reportComment(Request $request): JsonResponse
    {
        $this->writer->reportComment($request->user(), (int) $request->route('comment'), $this->reason($request), $this->community($request));

        return $this->json(['received' => true], 202);
    }

    private function postRules(Request $request): array
    {
        return [
            'body' => ['sometimes', 'nullable', 'string', 'max:'.config('feed.body_max')],
            'visibility' => $this->community($request) === null ? ['sometimes', 'required', Rule::in(['public', 'connections', 'private'])] : ['prohibited'],
            'images' => ['sometimes', 'array', 'list', 'max:'.config('feed.image_count')],
            'images.*' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:'.config('feed.image_kib'), 'dimensions:max_width=2048,max_height=2048'],
        ];
    }

    private function pagination(Request $request): array
    {
        $max = config('feed.page_max');
        $input = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.$max],
            'cursor' => ['sometimes', 'required', 'string', 'max:1024'],
        ]);

        return [(int) ($input['per_page'] ?? min($max, config('feed.page_default'))), $input['cursor'] ?? null];
    }

    private function commentBody(Request $request): string
    {
        return $request->validate(['body' => ['required', 'string', 'max:'.config('feed.comment_max')]])['body'];
    }

    private function reason(Request $request): string
    {
        return $request->validate(['reason' => ['required', 'string', Rule::in(ReportUser::REASONS)]])['reason'];
    }

    private function json(mixed $data, int $status = 200): JsonResponse
    {
        return ApiResponse::success($data, $status)->header('Cache-Control', 'no-store');
    }
}
