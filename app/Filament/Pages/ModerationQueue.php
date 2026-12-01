<?php

namespace App\Filament\Pages;

use App\Models\Administrator;
use App\Modules\Safety\Moderation\Cases;
use App\Modules\Safety\Moderation\Evidence;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\WithPagination;

class ModerationQueue extends AdminPage
{
    use WithPagination;

    protected const PERMISSION = 'moderation.queue';

    protected const MODE = 'all';

    protected static string|\UnitEnum|null $navigationGroup = 'Safety and moderation';

    protected static ?string $title = 'Moderation queue';

    public string $search = '';

    public string $status = '';

    public string $period = '0';

    public string $kind = '';

    public string $priority = '';

    public string $category = '';

    public string $assigned = '';

    public function updated(string $name): void
    {
        if (in_array($name, ['search', 'status', 'period', 'kind', 'priority', 'category', 'assigned'], true)) {
            $this->resetPage();
        }
    }

    protected function dataFor(Administrator $actor): array
    {
        $statuses = ['open', 'assigned', 'under_review', 'awaiting_information', 'escalated', 'resolved', 'dismissed'];
        $types = ['account', 'personal_post', 'personal_comment', 'community', 'community_post', 'community_comment', 'room_message', 'private_message', 'private_voice'];
        $priorities = ['low', 'normal', 'high', 'critical'];
        $categories = DB::table('moderation_cases')->select('category')->distinct()->orderBy('category')->limit(50)->pluck('category')->all();
        $moderators = DB::table('administrators')->whereIn('role', ['super', 'safety'])
            ->orderBy('name')->orderBy('id')->limit(50)->get(['id', 'name'])
            ->mapWithKeys(fn ($admin) => ['operator_'.$admin->id => $admin->name.' (#'.$admin->id.')'])->all();
        $rows = DB::table('moderation_cases as item')->leftJoin('administrators as assignee', 'assignee.id', '=', 'item.assigned_id')
            ->whereNotExists(fn ($q) => $q->from('moderation_conflicts')->where('administrator_id', $actor->id)->whereColumn('case_id', 'item.id')->selectRaw('1'))
            ->when(static::MODE === 'assigned', fn ($q) => $q->where('item.assigned_id', $actor->id))
            ->when(static::MODE === 'escalated', fn ($q) => $q->where('item.status', 'escalated'))
            ->when(static::MODE === 'eligibility', fn ($q) => $q->whereIn('item.category', ['eligibility_review', 'suspected_underage']))
            ->when($this->search !== '', function ($q) {
                $q->where('item.id', ctype_digit($this->search) && strlen($this->search) <= 18 ? (int) $this->search : 0);
            })
            ->when(in_array($this->kind, $types, true), fn ($q) => $q->where('item.type', $this->kind))
            ->when(in_array($this->category, $categories, true), fn ($q) => $q->where('item.category', $this->category))
            ->when(in_array($this->priority, $priorities, true), fn ($q) => $q->where('item.priority', $this->priority))
            ->when(in_array($this->status, $statuses, true), fn ($q) => $q->where('item.status', $this->status))
            ->when($this->assigned === 'mine', fn ($q) => $q->where('item.assigned_id', $actor->id))
            ->when($this->assigned === 'unassigned', fn ($q) => $q->whereNull('item.assigned_id'))
            ->when(isset($moderators[$this->assigned]), fn ($q) => $q->where('item.assigned_id', (int) substr($this->assigned, 9)))
            ->when(in_array($this->period, ['7', '30', '90'], true), fn ($q) => $q->where('item.created_at', '>=', now()->subDays((int) $this->period)))
            ->orderByRaw("CASE item.priority WHEN 'critical' THEN 1 WHEN 'high' THEN 2 WHEN 'normal' THEN 3 WHEN 'low' THEN 4 ELSE 0 END")->orderByDesc('item.id')
            ->paginate(25, ['item.id', 'item.type', 'item.category', 'item.priority', 'item.status', 'assignee.name', 'item.created_at']);

        return ['search' => 'Search by case ID', 'period' => true, 'allTime' => true, 'status' => $this->labels($statuses),
            'filters' => ['kind' => ['Report type', $this->labels($types)], 'priority' => ['Priority', $this->labels($priorities)],
                'category' => ['Category', $this->labels($categories)], 'assigned' => ['Assignment', ['mine' => 'Assigned to me', 'unassigned' => 'Unassigned', ...$moderators]]],
            'headings' => ['Case', 'Type', 'Category', 'Priority', 'Status', 'Assignee', 'Reported'],
            'rows' => $rows->getCollection()->map(fn ($row) => array_values((array) $row)), 'pagination' => $rows,
            'rowLinkPage' => ModerationCaseDetail::class,
            'empty' => 'No moderation cases match the selected filters.',
            'rowActions' => ['triage' => 'Triage', 'evidence' => 'Evidence', 'timeline' => 'Timeline', 'note' => 'Note', 'decision' => 'Decision']];
    }

    public function triageAction(): Action
    {
        return Action::make('triage')->requiresConfirmation()->schema([
            Select::make('operation')->label('Action')->options([
                'claim' => 'Claim', 'assign' => 'Assign or reassign', 'under_review' => 'Start review',
                'awaiting_information' => 'Await information', 'escalated' => 'Escalate',
                'priority' => 'Change priority', 'conflict' => 'Declare a conflict', 'specialist' => 'Escalate to specialists',
            ])->required(),
            TextInput::make('assignee')->label('Administrator ID')->integer()->minValue(1)->requiredIf('operation', 'assign'),
            Select::make('priority')->options($this->labels(['low', 'normal', 'high', 'critical']))->requiredIf('operation', 'priority'),
            Select::make('specialist_category')->options($this->labels(['child_safety', 'non_consensual_intimate_content']))->requiredIf('operation', 'specialist'),
            Select::make('reason')->options($this->labels(Cases::REASONS))->default('review_complete')->required(),
        ])->action(function (array $data, array $arguments): void {
            $actor = $this->actor();
            $id = (int) ($arguments['record'] ?? 0);
            $service = app(Cases::class);
            match ($data['operation']) {
                'claim' => $service->assign($actor, $id, $actor->id, claim: true),
                'assign' => $service->assign($actor, $id, (int) ($data['assignee'] ?? 0)),
                'priority' => $service->prioritize($actor, $id, $data['priority'] ?? ''),
                'conflict' => $service->conflict($actor, $id),
                'specialist' => $service->flagSpecialist($actor, $id, $data['specialist_category'] ?? ''),
                default => $service->transition($actor, $id, $data['operation'], $data['reason']),
            };
            Notification::make()->success()->title('Case updated')->send();
        });
    }

    public function decisionAction(): Action
    {
        return Action::make('decision')->requiresConfirmation()->fillForm(fn () => ['operation' => (string) Str::uuid()])
            ->schema([
                Hidden::make('operation')->required(),
                Select::make('action')->options(fn () => $this->labels(array_keys(array_filter(Cases::ACTIONS, $this->actor()->allows(...)))))->required(),
                Select::make('reason')->options($this->labels(Cases::REASONS))->required(),
                TextInput::make('hours')->label('Suspension hours (leave empty for indefinite)')->integer()->minValue(1)->maxValue(720),
                Textarea::make('internal_note')->label('Internal note')->maxLength(2000),
            ])->action(function (array $data, array $arguments): void {
                app(Cases::class)->decide($this->actor(), (int) ($arguments['record'] ?? 0), $data);
                Notification::make()->success()->title('Decision recorded')->send();
            });
    }

    public function evidenceAction(): Action
    {
        return Action::make('evidence')->requiresConfirmation()
            ->schema([Select::make('reason')->options($this->labels(['investigation', 'escalation_review']))->required()])
            ->action(function (array $data, array $arguments): void {
                $actor = $this->actor();
                $id = (int) ($arguments['record'] ?? 0);
                $type = app(Evidence::class)->grant($actor, $id, $data['reason']);
                $voice = $type === 'private_voice';
                $url = URL::temporarySignedRoute('filament.admin.moderation.'.($voice ? 'audio' : 'evidence'), now()->addMinutes(2), ['case' => $id, 'operator' => $actor->id, 'reason' => $data['reason']]);
                $body = '<a href="'.e($url).'" target="_blank" rel="noopener noreferrer">'.($voice ? 'Play reported voice note' : 'Open retained evidence').'</a>';
                Notification::make()->title('Case evidence')->body(new HtmlString($body))->persistent()->send();
            });
    }

    public function timelineAction(): Action
    {
        return Action::make('timeline')->modalHeading('Case timeline')->modalSubmitAction(false)->modalCancelActionLabel('Close')
            ->modalDescription(function (array $arguments): HtmlString {
                $rows = app(Cases::class)->history($this->actor(), (int) ($arguments['record'] ?? 0));
                $items = array_map(fn ($row) => '<li>'.e($row->created_at.' · '.$row->name.' · '.$row->action.' · '.$row->reason).'</li>', $rows);

                return new HtmlString($items === [] ? 'No actions recorded.' : '<ul>'.implode('', $items).'</ul>');
            });
    }

    public function noteAction(): Action
    {
        return Action::make('note')->schema([Textarea::make('internal_note')->required()->maxLength(2000)])
            ->action(function (array $data, array $arguments): void {
                app(Cases::class)->note($this->actor(), (int) ($arguments['record'] ?? 0), $data['internal_note']);
                Notification::make()->success()->title('Case note recorded')->send();
            });
    }

    protected function labels(array $values): array
    {
        return array_combine($values, array_map(fn ($value) => ucfirst(str_replace('_', ' ', $value)), $values));
    }
}
