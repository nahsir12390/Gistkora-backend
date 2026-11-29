<?php

namespace App\Filament\Pages;

use App\Models\Administrator;
use App\Modules\Admin\AdminCatalog;
use App\Modules\Admin\AdminTrends;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Livewire\WithPagination;

final class Communities extends AdminPage
{
    use WithPagination;

    protected const PERMISSION = 'communities';

    protected static ?string $title = 'Communities';

    protected static string|\UnitEnum|null $navigationGroup = 'Platform management';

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
        $states = ['pending' => 'Pending', 'active' => 'Active', 'rejected' => 'Rejected', 'suspended' => 'Suspended'];
        $search = str_replace(['%', '_', chr(92)], '', mb_substr(trim($this->search), 0, 60));
        $rows = DB::table('communities')->select('communities.id', 'name', 'status', 'visibility', 'communities.created_at', 'activity_restricted')
            ->selectSub(DB::table('community_memberships')->whereColumn('community_id', 'communities.id')->where('status', 'active')->selectRaw('COUNT(*)'), 'members')
            ->selectSub(DB::table('moderation_decisions as decision')->join('moderation_cases as item', 'item.id', '=', 'decision.case_id')
                ->join('community_reports as report', 'report.id', '=', 'item.report_id')->where('item.source', 'community_reports')
                ->whereColumn('report.community_id', 'communities.id')->whereIn('decision.action', ['close_community', 'suspend_community', 'restore_community'])
                ->orderByDesc('decision.id')->limit(1)->select('decision.action'), 'last_review')
            ->when($search !== '', fn ($query) => $query->where('name', 'like', $search.'%'))
            ->when(isset($states[$this->status]), fn ($query) => $query->where('status', $this->status))
            ->orderByDesc('id')->paginate(25);

        return ['search' => 'Search by name', 'status' => $states,
            'headings' => ['ID', 'Name', 'Status', 'Visibility', 'Submitted', 'Activity', 'Active members'],
            'rows' => $rows->getCollection()->map(fn ($row) => [$row->id, $row->name,
                $row->status === 'suspended' && $row->last_review === 'close_community' ? 'closed' : $row->status, $row->visibility,
                $row->created_at, $row->activity_restricted ? 'Read-only' : 'Normal', $row->members]), 'pagination' => $rows,
            'rowActions' => ['details' => 'Details', 'review' => 'Review', ...($actor->allows('moderation.audit') ? ['communityHistory' => 'History'] : [])], 'pendingAction' => 'review'];
    }

    public function detailsAction(): Action
    {
        return Action::make('details')->modalHeading('Community submission')->modalSubmitAction(false)->modalCancelActionLabel('Close')
            ->modalDescription(function (array $arguments): string {
                $this->actor();
                $row = DB::table('communities')->where('id', (int) ($arguments['record'] ?? 0))->first(['description', 'membership_policy']);
                abort_if($row === null, 404);

                return ucfirst($row->membership_policy).' membership. '.$row->description;
            });
    }

    public function communityHistoryAction(): Action
    {
        return Action::make('communityHistory')->modalHeading('Community moderation history')->modalSubmitAction(false)->modalCancelActionLabel('Close')
            ->modalDescription(function (array $arguments): HtmlString {
                abort_unless($this->actor()->allows('moderation.audit'), 403);
                $id = (int) ($arguments['record'] ?? 0);
                abort_unless(DB::table('communities')->where('id', $id)->exists(), 404);
                $events = DB::table('community_moderation_actions')->where('community_id', $id)->orderByDesc('id')->limit(20)->get(['action', 'created_at']);

                return new HtmlString($events->isEmpty() ? 'No moderation events recorded.' : '<ol>'.$events->map(
                    fn ($event) => '<li>'.e(AdminTrends::label($event->action)).' · '.e($event->created_at).'</li>'
                )->implode('').'</ol>');
            });
    }

    public function reviewAction(): Action
    {
        return Action::make('review')->requiresConfirmation()->visible(fn () => $this->actor()->allows('community.review'))
            ->schema([
                Select::make('decision')->options(['approve' => 'Approve', 'reject' => 'Reject'])->required(),
                Textarea::make('reason')->requiredIf('decision', 'reject')->maxLength(250),
            ])->action(function (array $data, array $arguments): void {
                app(AdminCatalog::class)->community($this->actor(), (int) ($arguments['record'] ?? 0), $data['decision'], $data['reason'] ?? '');
                Notification::make()->success()->title('Community review recorded')->send();
            });
    }
}
