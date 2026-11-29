<?php

namespace App\Filament\Pages;

use App\Models\Administrator;
use App\Modules\Admin\AdminTrends;
use App\Modules\Safety\Moderation\Appeals;
use App\Modules\Safety\Moderation\Cases;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Livewire\WithPagination;

final class ModerationAppeals extends AdminPage
{
    use WithPagination;

    protected const PERMISSION = 'moderation.appeal';

    protected static ?string $title = 'Appeals';

    protected static string|\UnitEnum|null $navigationGroup = 'Safety and moderation';

    public string $search = '';

    public string $status = '';

    public function updated(string $name): void
    {
        if (in_array($name, ['search', 'status'], true)) {
            $this->resetPage();
        }
    }

    protected function dataFor(Administrator $actor): array
    {
        $states = ['submitted', 'under_review', 'escalated', 'accepted', 'rejected', 'closed'];
        $rows = DB::table('moderation_appeals as appeal')->join('moderation_decisions as decision', 'decision.id', '=', 'appeal.decision_id')
            ->whereNotExists(fn ($q) => $q->from('moderation_conflicts')->where('administrator_id', $actor->id)->whereColumn('case_id', 'decision.case_id')->selectRaw('1'))
            ->when(in_array($this->status, $states, true), fn ($q) => $q->where('appeal.status', $this->status))
            ->when($this->search !== '', function ($q) {
                $id = ctype_digit($this->search) && strlen($this->search) <= 18 ? (int) $this->search : 0;
                $q->where(fn ($filter) => $filter->where('appeal.id', $id)->orWhere('decision.id', $id));
            })
            ->orderByDesc('appeal.id')->paginate(25, ['appeal.id', 'appeal.decision_id', 'decision.action', 'appeal.status', 'appeal.created_at']);

        return ['search' => 'Search by appeal or decision ID', 'status' => array_combine($states, array_map(AdminTrends::label(...), $states)),
            'headings' => ['Appeal', 'Original decision', 'Action', 'Status', 'Submitted'],
            'rows' => $rows->getCollection()->map(fn ($row) => [$row->id, $row->decision_id, AdminTrends::label($row->action), $row->status, $row->created_at]),
            'pagination' => $rows, 'rowActions' => ['progress' => 'Review', 'explanation' => 'Explanation']];
    }

    public function progressAction(): Action
    {
        return Action::make('progress')->requiresConfirmation()->schema([
            Select::make('status')->options(['under_review' => 'Start independent review', 'escalated' => 'Escalate', 'accepted' => 'Accept', 'rejected' => 'Reject', 'closed' => 'Close'])->required(),
            Select::make('reason')->options(array_combine(Cases::REASONS, array_map(fn ($reason) => ucfirst(str_replace('_', ' ', $reason)), Cases::REASONS)))->required(),
        ])->action(function (array $data, array $arguments): void {
            app(Appeals::class)->review($this->actor(), (int) ($arguments['record'] ?? 0), $data['status'], $data['reason']);
            Notification::make()->success()->title('Appeal updated')->send();
        });
    }

    public function explanationAction(): Action
    {
        return Action::make('explanation')->modalHeading('Appeal explanation')->modalSubmitAction(false)->modalCancelActionLabel('Close')
            ->modalDescription(fn (array $arguments): string => app(Appeals::class)->explanation($this->actor(), (int) ($arguments['record'] ?? 0)));
    }
}
