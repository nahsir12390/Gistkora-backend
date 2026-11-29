<?php

namespace App\Modules\Communities;

use App\Http\Responses\ApiException;
use App\Models\User;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ManageCommunity
{
    public function __construct(private CommunityAccess $access) {}

    public function create(User $actor, array $input): int
    {
        try {
            return DB::transaction(function () use ($actor, $input): int {
                abort_unless(User::query()->lockForUpdate()->findOrFail($actor->id)->canAccessAdultFeatures(), 403);
                $input = $this->settings((object) ['visibility' => 'private', 'membership_policy' => 'approval'], $input);
                $id = DB::table('communities')->insertGetId([...$input, 'owner_id' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
                DB::table('community_memberships')->insert([
                    'community_id' => $id, 'user_id' => $actor->id, 'role' => 'owner', 'status' => 'active',
                    'created_at' => now(), 'updated_at' => now(),
                ]);

                return $id;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['slug' => 'The slug has already been taken.']);
        }
    }

    public function edit(User $actor, int $id, array $input): void
    {
        try {
            $this->ownerChange($actor, $id, fn (object $community) => DB::table('communities')->where('id', $id)
                ->update([...$this->settings($community, $input), 'updated_at' => now()]));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['slug' => 'The slug has already been taken.']);
        }
    }

    public function ownerChange(User $actor, int $id, Closure $change): mixed
    {
        return $this->locked($actor, $id, function (object $community) use ($actor, $change): mixed {
            abort_unless($community->owner_id === $actor->id && in_array($community->status, ['pending', 'active'], true), 404);
            CommunityAccess::requireActivity($community);

            return $change($community);
        });
    }

    public function join(User $actor, int $id): array
    {
        return $this->locked($actor, $id, function (object $community) use ($actor, $id): array {
            abort_unless($this->access->available($actor->id)->where('communities.id', $id)->exists(), 404);
            $query = $this->access->membership($id, $actor->id);
            $member = $query->first();
            abort_if($member?->status === 'removed', 404);
            if ($member && in_array($member->status, ['active', 'pending'], true)) {
                return ['status' => $member->status, 'role' => $member->status === 'active' ? $member->role : null];
            }
            if ($member?->status === 'rejected') {
                return ['status' => 'rejected', 'role' => null];
            }
            CommunityAccess::requireActivity($community);
            $status = $community->visibility === 'public' && $community->membership_policy === 'open' ? 'active' : 'pending';
            DB::table('community_memberships')->insert([
                'community_id' => $id, 'user_id' => $actor->id, 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return ['status' => $status, 'role' => $status === 'active' ? 'member' : null];
        });
    }

    public function leave(User $actor, int $id): void
    {
        $this->locked($actor, $id, function (object $community) use ($actor, $id): void {
            if ($community->owner_id === $actor->id) {
                throw new ApiException(409, 'community_owner_cannot_leave', 'Transfer ownership before leaving.');
            }
            $this->access->membership($id, $actor->id)->whereIn('status', ['active', 'pending'])->delete();
        });
    }

    public function locked(User $actor, int $id, Closure $change): mixed
    {
        return DB::transaction(function () use ($actor, $id, $change): mixed {
            $community = DB::table('communities')->where('id', $id)->lockForUpdate()->first();
            abort_if($community === null, 404);
            abort_unless(User::query()->lockForUpdate()->findOrFail($actor->id)->canAccessAdultFeatures(), 403);

            return $change($community);
        }, attempts: 3);
    }

    private function settings(object $current, array $input): array
    {
        if (($input['visibility'] ?? $current->visibility) === 'private') {
            if (($input['membership_policy'] ?? null) === 'open') {
                throw ValidationException::withMessages(['membership_policy' => 'Private communities require approval.']);
            }
            $input['membership_policy'] = 'approval';
        }

        return $input;
    }
}
