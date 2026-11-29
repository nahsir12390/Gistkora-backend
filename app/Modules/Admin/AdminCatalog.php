<?php

namespace App\Modules\Admin;

use App\Models\Administrator;
use App\Modules\Communities\CommunityModeration;
use App\Modules\Profiles\Interest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class AdminCatalog
{
    public function __construct(private AdminAudit $audit, private CommunityModeration $communities) {}

    public function community(Administrator $actor, int $id, string $decision, string $reason): void
    {
        $reason = trim($reason);
        Validator::make(compact('decision', 'reason'), [
            'decision' => ['required', 'in:approve,reject'],
            'reason' => ['required_if:decision,reject', 'string', 'max:250'],
        ])->validate();
        $changed = DB::transaction(function () use ($actor, $id, $decision, $reason): bool {
            $actor = $this->actor($actor, 'community.review');
            $reason = $reason ?: 'Approved after review';
            $changed = $this->communities->review($id, $decision, $reason);
            $this->audit->record($actor, 'community.'.$decision, 'community', $id, $reason, $changed ? 'success' : 'conflict');

            return $changed;
        }, attempts: 3);
        if (! $changed) {
            throw ValidationException::withMessages(['reason' => 'This community is no longer awaiting review.']);
        }
    }

    public function interest(Administrator $actor, ?int $id, string $name, bool $active, ?string $slug = null): void
    {
        $data = Validator::make(['name' => trim($name), 'slug' => $slug], [
            'name' => ['required', 'string', 'max:100'],
            'slug' => $id === null ? ['required', 'string', 'max:64', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', 'unique:interests,slug'] : ['nullable'],
        ])->validate();
        DB::transaction(function () use ($actor, $id, $data, $active): void {
            $actor = $this->actor($actor, 'interest.write');
            $interest = $id === null ? new Interest : Interest::query()->lockForUpdate()->findOrFail($id);
            $interest->forceFill(['name' => $data['name'], 'active' => $active]);
            if ($id === null) {
                $interest->forceFill(['slug' => $data['slug']]);
            }
            if ($interest->isDirty()) {
                $interest->save();
                $this->audit->record($actor, $id === null ? 'interest.created' : 'interest.updated', 'interest', $interest->id);
            }
        }, attempts: 3);
    }

    private function actor(Administrator $actor, string $permission): Administrator
    {
        $current = Administrator::query()->lockForUpdate()->findOrFail($actor->id);
        abort_unless($current->allows($permission), 403);

        return $current;
    }
}
