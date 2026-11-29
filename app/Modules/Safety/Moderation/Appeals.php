<?php

namespace App\Modules\Safety\Moderation;

use App\Models\Administrator;
use App\Models\User;
use App\Modules\Admin\AdminAudit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class Appeals
{
    public const ACTIONS = ['warn', 'remove_content', 'restrict_content', 'suspend', 'restrict_community', 'suspend_community', 'close_community', 'eligibility_review', 'eligibility_reject'];

    public function __construct(private Cases $cases, private Restrictions $restrictions, private AdminAudit $audit) {}

    public function owned(int $user): Builder
    {
        return DB::table('moderation_appeals as appeal')->join('moderation_decisions as decision', 'decision.id', '=', 'appeal.decision_id')
            ->where('decision.user_id', $user)->select('appeal.id', 'appeal.decision_id', 'appeal.explanation', 'appeal.status', 'appeal.outcome_reason', 'appeal.created_at', 'appeal.updated_at');
    }

    public function decisions(int $user): Builder
    {
        return DB::table('moderation_decisions as decision')->where('user_id', $user)->whereIn('action', self::ACTIONS)
            ->where('created_at', '>=', now()->subDays(config('moderation.appeal_days')))
            ->whereNotExists(fn (Builder $query) => $query->from('moderation_appeals')->whereColumn('decision_id', 'decision.id')->selectRaw('1'));
    }

    public function submit(User $actor, int $decision, string $explanation): int
    {
        return DB::transaction(function () use ($actor, $decision, $explanation): int {
            User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless(DB::table('moderation_decisions')->where('id', $decision)->where('user_id', $actor->id)->exists(), 404);
            abort_if($this->owned($actor->id)->where('appeal.decision_id', $decision)->exists(), 409);
            abort_unless($this->decisions($actor->id)->where('decision.id', $decision)->exists(), 409);
            abort_if($this->owned($actor->id)->where('appeal.created_at', '>=', now()->subDay())->count() >= config('moderation.appeals_per_day'), 429);
            $id = DB::table('moderation_appeals')->insertGetId([
                'decision_id' => $decision, 'explanation' => Crypt::encryptString($explanation), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->restrictions->notice($actor->id, 'appeal_received', $decision);

            return $id;
        }, attempts: 3);
    }

    public function review(Administrator $actor, int $id, string $status, string $reason): void
    {
        Validator::make(compact('status', 'reason'), [
            'status' => ['required', 'in:under_review,escalated,accepted,rejected,closed'], 'reason' => ['required', Rule::in(Cases::REASONS)],
        ])->validate();
        DB::transaction(function () use ($actor, $id, $status, $reason): void {
            $appeal = DB::table('moderation_appeals')->where('id', $id)->lockForUpdate()->firstOrFail();
            $decision = DB::table('moderation_decisions')->where('id', $appeal->decision_id)->firstOrFail();
            $case = DB::table('moderation_cases')->where('id', $decision->case_id)->lockForUpdate()->firstOrFail();
            $actor = $this->cases->authorize($actor, $case, $status === 'escalated' ? 'moderation.escalate' : 'moderation.appeal');
            abort_if($decision->administrator_id === $actor->id && $status !== 'escalated', 403);
            $allowed = [
                'submitted' => ['under_review', 'escalated'],
                'under_review' => ['accepted', 'rejected', 'closed', 'escalated'],
                'escalated' => ['under_review'],
            ];
            if ($appeal->status === $status && $appeal->reviewer_id === $actor->id) {
                return;
            }
            abort_unless(in_array($status, $allowed[$appeal->status] ?? [], true), 409);
            abort_if($appeal->reviewer_id && $appeal->reviewer_id !== $actor->id
                && ! in_array($appeal->status, ['submitted', 'escalated'], true) && $status !== 'escalated', 403);
            $closed = in_array($status, ['accepted', 'rejected', 'closed'], true);
            DB::table('moderation_appeals')->where('id', $id)->update([
                'status' => $status, 'reviewer_id' => $actor->id, 'outcome_reason' => $closed ? $reason : null, 'updated_at' => now(),
            ]);
            if ($closed) {
                $this->restrictions->notice($decision->user_id, 'appeal_'.$status, $decision->id);
            }
            $this->audit->record($actor, 'appeal.'.$status, 'moderation_appeal', $id, $reason);
        }, attempts: 3);
    }

    public function explanation(Administrator $actor, int $id): string
    {
        return DB::transaction(function () use ($actor, $id): string {
            $appeal = DB::table('moderation_appeals')->where('id', $id)->lockForUpdate()->firstOrFail();
            $decision = DB::table('moderation_decisions')->where('id', $appeal->decision_id)->firstOrFail();
            $case = DB::table('moderation_cases')->where('id', $decision->case_id)->lockForUpdate()->firstOrFail();
            $actor = $this->cases->authorize($actor, $case, 'moderation.appeal');
            abort_unless($appeal->reviewer_id === $actor->id && $appeal->status === 'under_review' && $decision->administrator_id !== $actor->id, 403);
            $this->audit->record($actor, 'appeal.explanation_read', 'moderation_appeal', $id);

            return Crypt::decryptString($appeal->explanation);
        });
    }
}
