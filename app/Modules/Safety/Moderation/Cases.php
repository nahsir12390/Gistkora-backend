<?php

namespace App\Modules\Safety\Moderation;

use App\Models\Administrator;
use App\Models\User;
use App\Modules\Admin\AdminAudit;
use App\Modules\Communities\CommunityModeration;
use App\Modules\Communities\Rooms\RoomChanged;
use App\Modules\Messaging\ConversationChanged;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class Cases
{
    public const REASONS = ['policy_violation', 'insufficient_evidence', 'safety_risk', 'eligibility_concern', 'review_complete', 'administrative_correction'];

    public const ACTIONS = [
        'dismiss' => 'moderation.review', 'warn' => 'moderation.review',
        'remove_content' => 'moderation.content', 'restrict_content' => 'moderation.content',
        'suspend' => 'moderation.suspend', 'reinstate' => 'moderation.reinstate',
        'restrict_community' => 'moderation.community', 'suspend_community' => 'moderation.community',
        'close_community' => 'moderation.community', 'restore_community' => 'moderation.community',
        'eligibility_review' => 'moderation.eligibility', 'eligibility_reject' => 'moderation.eligibility',
    ];

    public function __construct(private ReportSources $sources, private AdminAudit $audit, private Restrictions $restrictions) {}

    public function assign(Administrator $actor, int $id, int $assignee, bool $claim = false): void
    {
        DB::transaction(function () use ($actor, $id, $assignee, $claim): void {
            $case = $this->locked($id);
            $actor = $this->authorize($actor, $case, $claim ? 'moderation.review' : 'moderation.assign');
            if ($claim) {
                abort_unless($assignee === $actor->id && ($case->assigned_id === null || $case->assigned_id === $actor->id), 409);
            }
            $target = Administrator::query()->findOrFail($assignee);
            $this->authorize($target, $case, 'moderation.review');
            abort_if(in_array($case->status, ['resolved', 'dismissed'], true), 409);
            if ($case->assigned_id !== $assignee) {
                DB::table('moderation_cases')->where('id', $id)->update([
                    'assigned_id' => $assignee, 'status' => $case->status === 'open' ? 'assigned' : $case->status, 'updated_at' => now(),
                ]);
                $this->audit->record($actor, 'moderation.assigned', 'moderation_case', $id, 'Moderator #'.$assignee);
            }
        }, attempts: 3);
    }

    public function openEligibility(Administrator $actor, int $id): void
    {
        DB::transaction(function () use ($actor, $id): void {
            $actor = Administrator::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($actor->allows('moderation.eligibility'), 403);
            $user = User::query()->lockForUpdate()->findOrFail($id);
            abort_if(strcasecmp($actor->email, $user->email) === 0, 403);
            $event = DB::table('adult_eligibility_events')->where('user_id', $id)
                ->whereIn('reason', ['self_declared_adult', 'self_declared_underage'])->orderByDesc('id')->first();
            abort_if($event === null, 404);
            if (DB::table('moderation_cases')->insertOrIgnore([
                'source' => 'eligibility', 'report_id' => $event->id, 'type' => 'account',
                'category' => 'eligibility_review', 'status' => 'assigned', 'priority' => 'normal', 'assigned_id' => $actor->id,
                'created_at' => now(), 'updated_at' => now(),
            ])) {
                $case = DB::table('moderation_cases')->where('source', 'eligibility')->where('report_id', $event->id)->value('id');
                $this->audit->record($actor, 'moderation.eligibility_case_opened', 'moderation_case', $case, 'eligibility_concern');
            }
        }, attempts: 3);
    }

    public function conflict(Administrator $actor, int $id): void
    {
        DB::transaction(function () use ($actor, $id): void {
            $case = $this->locked($id);
            $current = Administrator::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($current->allows('moderation.review'), 403);
            if (DB::table('moderation_conflicts')->insertOrIgnore(['case_id' => $id, 'administrator_id' => $actor->id])) {
                if ($case->assigned_id === $actor->id) {
                    DB::table('moderation_cases')->where('id', $id)->update(['assigned_id' => null, 'status' => $case->resolved_at ? $case->status : 'escalated', 'updated_at' => now()]);
                }
                $this->audit->record($current, 'moderation.conflict_declared', 'moderation_case', $id);
            }
        }, attempts: 3);
    }

    public function transition(Administrator $actor, int $id, string $status, string $reason): void
    {
        Validator::make(compact('reason'), ['reason' => ['required', Rule::in(self::REASONS)]])->validate();
        DB::transaction(function () use ($actor, $id, $status, $reason): void {
            $case = $this->locked($id);
            $actor = $this->authorize($actor, $case, $status === 'escalated' ? 'moderation.escalate' : 'moderation.review', assigned: true);
            $allowed = [
                'assigned' => ['under_review', 'escalated'],
                'under_review' => ['awaiting_information', 'escalated'],
                'awaiting_information' => ['under_review', 'escalated'],
                'escalated' => ['under_review'],
            ];
            if ($status === $case->status) {
                return;
            }
            abort_unless(in_array($status, $allowed[$case->status] ?? [], true), 409);
            $this->status($case, $status);
            $this->audit->record($actor, 'moderation.'.$status, 'moderation_case', $id, $reason);
        }, attempts: 3);
    }

    public function prioritize(Administrator $actor, int $id, string $priority): void
    {
        abort_unless(in_array($priority, ['low', 'normal', 'high', 'critical'], true), 422);
        DB::transaction(function () use ($actor, $id, $priority): void {
            $case = $this->locked($id);
            $actor = $this->authorize($actor, $case, 'moderation.review', assigned: true);
            abort_if($case->resolved_at !== null, 409);
            if ($case->priority !== $priority) {
                DB::table('moderation_cases')->where('id', $id)->update(['priority' => $priority, 'updated_at' => now()]);
                $this->audit->record($actor, 'moderation.priority_changed', 'moderation_case', $id, $priority);
            }
        }, attempts: 3);
    }

    public function flagSpecialist(Administrator $actor, int $id, string $category): void
    {
        abort_unless(in_array($category, ['child_safety', 'non_consensual_intimate_content'], true), 422);
        DB::transaction(function () use ($actor, $id, $category): void {
            $case = $this->locked($id);
            $actor = $this->authorize($actor, $case, 'moderation.escalate', assigned: true);
            abort_if($case->resolved_at !== null, 409);
            DB::table('moderation_cases')->where('id', $id)->update(['category' => $category, 'priority' => 'critical', 'updated_at' => now()]);
            $this->status($case, 'escalated');
            $this->audit->record($actor, 'moderation.specialist_escalation', 'moderation_case', $id, $category);
        });
    }

    public function history(Administrator $actor, int $id): array
    {
        return DB::transaction(function () use ($actor, $id): array {
            $case = $this->locked($id);
            $actor = $this->authorize($actor, $case, 'moderation.review', assigned: ! $actor->allows('moderation.audit'));
            $this->audit->record($actor, 'moderation.history_read', 'moderation_case', $id);

            $events = DB::table('administrator_audits as audit')->leftJoin('administrators as actor', 'actor.id', '=', 'audit.administrator_id')
                ->where('audit.target', 'moderation_case')->where('audit.target_id', $id)
                ->where('audit.action', '<>', 'moderation.history_read')->orderByDesc('audit.id')->limit(30)
                ->get(['audit.action', 'audit.created_at', 'audit.reason', 'actor.name'])->all();
            if ($case->assigned_id === $actor->id) {
                $notes = DB::table('moderation_case_notes as note')->join('administrators as author', 'author.id', '=', 'note.administrator_id')
                    ->where('note.case_id', $id)->orderByDesc('note.id')->limit(15)->get(['note.body', 'note.created_at', 'author.name']);
                $decisions = DB::table('moderation_decisions as decision')->join('administrators as author', 'author.id', '=', 'decision.administrator_id')
                    ->where('decision.case_id', $id)->whereNotNull('decision.internal_note')->orderByDesc('decision.id')->limit(10)
                    ->get(['decision.internal_note as body', 'decision.created_at', 'author.name']);
                foreach ($notes->concat($decisions) as $note) {
                    $events[] = (object) ['action' => 'Internal note', 'created_at' => $note->created_at, 'name' => $note->name,
                        'reason' => Crypt::decryptString($note->body)];
                }
            }

            return $events;
        });
    }

    public function note(Administrator $actor, int $id, string $body): void
    {
        $body = trim($body);
        Validator::make(compact('body'), ['body' => ['required', 'string', 'max:2000']])->validate();
        DB::transaction(function () use ($actor, $id, $body): void {
            $case = $this->locked($id);
            $actor = $this->authorize($actor, $case, 'moderation.review', assigned: true);
            abort_if($case->resolved_at !== null, 409);
            DB::table('moderation_case_notes')->insert([
                'case_id' => $id, 'administrator_id' => $actor->id, 'body' => Crypt::encryptString($body),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record($actor, 'moderation.note_added', 'moderation_case', $id);
        });
    }

    public function decide(Administrator $actor, int $id, array $input): int
    {
        $input = Validator::make($input, [
            'action' => ['required', Rule::in(array_keys(self::ACTIONS))], 'reason' => ['required', Rule::in(self::REASONS)],
            'operation' => ['required', 'uuid'], 'hours' => ['nullable', 'integer', 'between:1,720'],
            'internal_note' => ['nullable', 'string', 'max:2000'],
        ])->validate();

        return DB::transaction(function () use ($actor, $id, $input): int {
            $case = $this->locked($id);
            $action = $input['action'];
            $actor = $this->authorize($actor, $case, self::ACTIONS[$action], assigned: true);
            $old = DB::table('moderation_decisions')->where('operation', $input['operation'])->first();
            if ($old) {
                abort_unless($old->case_id === $id && $old->administrator_id === $actor->id && $old->action === $action
                    && $old->reason === $input['reason'] && ($old->internal_note === null ? null : Crypt::decryptString($old->internal_note)) === ($input['internal_note'] ?? null), 409);
                if ($action === 'suspend') {
                    $hours = DB::table('account_restrictions')->where('decision_id', $old->id)
                        ->selectRaw(DB::connection()->getDriverName() === 'pgsql'
                            ? 'TRUNC(EXTRACT(EPOCH FROM (expires_at - created_at)) / 3600) AS duration'
                            : 'TIMESTAMPDIFF(HOUR, created_at, expires_at) AS duration')->firstOrFail()->duration;
                    abort_unless($hours === (isset($input['hours']) ? (int) $input['hours'] : null), 409);
                }

                return $old->id;
            }
            $restoration = in_array($action, ['reinstate', 'restore_community'], true);
            abort_unless($restoration ? $case->status === 'resolved' : in_array($case->status, ['under_review', 'escalated'], true), 409);
            $target = $this->sources->target($case);
            $owner = isset($target->comment_id) ? $target->commenter_id : $target->owner_id;
            abort_if($owner === null, 404);
            $user = User::query()->lockForUpdate()->findOrFail($owner);
            $decision = DB::table('moderation_decisions')->insertGetId([
                'case_id' => $id, 'administrator_id' => $actor->id, 'user_id' => $action === 'dismiss' ? null : $owner,
                'action' => $action, 'reason' => $input['reason'], 'operation' => $input['operation'],
                'internal_note' => isset($input['internal_note']) ? Crypt::encryptString($input['internal_note']) : null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            match ($action) {
                'suspend' => $this->restrictions->suspend($user, $decision, isset($input['hours']) ? (int) $input['hours'] : null),
                'reinstate' => $this->reinstate($user, $id, $decision),
                'remove_content', 'restrict_content' => $this->remove($case, $target),
                'restrict_community', 'suspend_community', 'close_community', 'restore_community' => $this->community($case, $target, $action, $input['reason']),
                'eligibility_review', 'eligibility_reject' => $this->eligibility($user, $case, $action),
                default => null,
            };
            if ($action !== 'dismiss') {
                $this->restrictions->notice($owner, $action, $decision);
            }
            if (! $restoration) {
                $this->status($case, $action === 'dismiss' ? 'dismissed' : 'resolved');
            }
            $this->audit->record($actor, 'moderation.'.$action, 'moderation_case', $id, $input['reason']);

            return $decision;
        }, attempts: 3);
    }

    public function authorize(Administrator $actor, object $case, string $permission, bool $assigned = false): Administrator
    {
        $current = Administrator::query()->lockForUpdate()->findOrFail($actor->id);
        abort_unless($current->allows($permission), 403);
        abort_if($assigned && $case->assigned_id !== $current->id, 403);
        abort_if(DB::table('moderation_conflicts')->where('case_id', $case->id)->where('administrator_id', $current->id)->exists(), 403);
        $target = $this->sources->target($case);
        abort_if(DB::table('users')->whereIn('id', array_filter([$target->reporter_id, $target->owner_id, $target->commenter_id ?? null]))
            ->where('email', $current->email)->exists(), 403);

        return $current;
    }

    private function locked(int $id): object
    {
        return DB::table('moderation_cases')->where('id', $id)->lockForUpdate()->firstOrFail();
    }

    private function status(object $case, string $status): void
    {
        $closed = in_array($status, ['resolved', 'dismissed'], true);
        DB::table('moderation_cases')->where('id', $case->id)->update(['status' => $status, 'resolved_at' => $closed ? now() : null, 'updated_at' => now()]);
        if (isset(ReportSources::SOURCES[$case->source])) {
            DB::table(ReportSources::table($case->source))->where('id', $case->report_id)->update([
                'status' => $closed ? $status : 'in_review', 'updated_at' => now(),
            ]);
        }
    }

    private function reinstate(User $user, int $case, int $decision): void
    {
        abort_unless(DB::table('account_restrictions as restriction')->join('moderation_decisions as decision', 'decision.id', '=', 'restriction.decision_id')
            ->where('restriction.user_id', $user->id)->whereNull('restriction.ended_at')->where('decision.case_id', $case)->exists(), 409);
        abort_unless($this->restrictions->reinstate($user, $decision), 409);
    }

    private function eligibility(User $user, object $case, string $action): void
    {
        abort_unless($case->type === 'account', 422);
        $before = $user->adultEligibilityStatus();
        $after = $action === 'eligibility_reject' || $before === 'rejected' ? 'rejected' : 'review_required';
        $user->forceFill(['adult_eligibility_status' => $after])->save();
        DB::table('adult_eligibility_events')->insert([
            'user_id' => $user->id, 'actor_user_id' => null, 'from_status' => $before, 'to_status' => $after,
            'reason' => 'platform_review', 'created_at' => now(),
        ]);
    }

    private function community(object $case, object $target, string $action, string $reason): void
    {
        abort_unless($case->type === 'community', 422);
        DB::table('communities')->where('id', $target->target_id)->lockForUpdate()->firstOrFail();
        $original = null;
        if ($action === 'restore_community') {
            $original = DB::table('moderation_decisions')->where('case_id', $case->id)
                ->whereIn('action', ['restrict_community', 'suspend_community', 'close_community'])->first(['id', 'action']);
            abort_if($original === null, 409);
            $effects = $original->action === 'restrict_community' ? ['restrict_community'] : ['suspend_community', 'close_community'];
            $newer = DB::table('moderation_decisions as other')
                ->join('moderation_cases as related', 'related.id', '=', 'other.case_id')
                ->join('community_reports as report', 'report.id', '=', 'related.report_id')
                ->where('related.source', 'community_reports')->where('report.community_id', $target->target_id)
                ->whereIn('other.action', $effects)->where('other.id', '>', $original->id)->exists();
            abort_if($newer, 409);
        }
        $transition = match ($action) {
            'restrict_community' => 'restrict_activity',
            'restore_community' => $original->action === 'restrict_community' ? 'restore_activity' : 'restore',
            default => 'suspend',
        };
        abort_unless(app(CommunityModeration::class)->review($target->target_id, $transition, $reason), 409);
    }

    private function remove(object $case, object $target): void
    {
        [$table, $id] = match ($case->type) {
            'personal_post', 'community_post' => ['posts', $target->target_id],
            'personal_comment', 'community_comment' => ['post_comments', $target->comment_id],
            'room_message' => ['room_messages', $target->target_id],
            'private_message', 'private_voice' => ['private_messages', $target->target_id],
            default => throw ValidationException::withMessages(['action' => 'This case has no removable content.']),
        };
        $removed = DB::table($table)->where('id', $id)->whereNull('deleted_at')->update(['deleted_at' => now()]);
        if ($removed && $table === 'room_messages') {
            event(new RoomChanged($target->room_id));
        }
        if ($removed && $table === 'private_messages') {
            event(new ConversationChanged([$target->lower_user_id, $target->higher_user_id], 'message_removed'));
        }
    }
}
