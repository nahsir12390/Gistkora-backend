<?php

namespace App\Filament\Pages;

use App\Models\Administrator;
use App\Modules\Safety\Moderation\Cases;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;

final class ModerationCaseDetail extends ModerationQueue
{
    protected const PERMISSION = 'moderation.review';

    protected static ?string $slug = 'moderation/cases/{case}';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'admin.moderation-case';

    #[Locked]
    public int $caseId;

    public function mount(string $case): void
    {
        abort_unless(ctype_digit($case) && strlen($case) <= 18 && (int) $case > 0, 404);
        $this->caseId = (int) $case;
    }

    #[Unexposed]
    public function getTitle(): string
    {
        return 'Case #'.$this->caseId;
    }

    #[Unexposed]
    public function getBreadcrumbs(): array
    {
        return [ModerationQueue::getUrl() => 'Moderation queue', 'Case #'.$this->caseId];
    }

    protected function dataFor(Administrator $actor): array
    {
        return DB::transaction(function () use ($actor): array {
            $case = DB::table('moderation_cases')->where('id', $this->caseId)->lockForUpdate()->firstOrFail();
            $service = app(Cases::class);
            $actor = $service->authorize($actor, $case, 'moderation.review');
            $assigned = $case->assigned_id === $actor->id;
            $historyAllowed = $assigned || $actor->allows('moderation.audit');
            $open = $case->resolved_at === null;
            $evidence = $assigned && $open && $actor->allows('moderation.evidence')
                && ! in_array($case->category, ['child_safety', 'non_consensual_intimate_content'], true)
                && ($case->type !== 'private_message' || $actor->allows('moderation.private'))
                && ($case->type !== 'private_voice' || $actor->allows('moderation.voice'));
            $decisions = $historyAllowed ? DB::table('moderation_decisions')->where('case_id', $case->id)
                ->orderByDesc('id')->limit(20)->get(['id', 'action', 'reason', 'created_at']) : collect();
            $appeals = $historyAllowed && $actor->allows('moderation.appeal')
                ? DB::table('moderation_appeals')->whereIn('decision_id', $decisions->pluck('id'))
                    ->orderByDesc('id')->limit(20)->get(['id', 'decision_id', 'status', 'created_at']) : collect();

            return ['case' => $case, 'assigned' => $case->assigned_id ? Administrator::query()->whereKey($case->assigned_id)->value('name') : null,
                'timeline' => $historyAllowed ? $service->history($actor, $case->id) : [], 'decisions' => $decisions, 'appeals' => $appeals,
                'triage' => $open, 'note' => $assigned && $open, 'evidence' => $evidence,
                'decision' => $assigned && (in_array($case->status, ['under_review', 'escalated'], true)
                    || ($case->status === 'resolved' && ($actor->allows('moderation.reinstate') || $actor->allows('moderation.community'))))];
        }, attempts: 3);
    }
}
