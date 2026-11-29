<?php

namespace App\Filament\Pages;

use App\Models\Administrator;
use App\Modules\Admin\AdminTrends;
use Filament\Actions\Action;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Livewire\WithPagination;

class AuditLogs extends AdminPage
{
    use WithPagination;

    protected const PERMISSION = 'audits';

    protected const MODERATION = false;

    protected static ?string $title = 'Audit logs';

    protected static string|\UnitEnum|null $navigationGroup = 'Operations';

    public string $search = '';

    public string $status = '';

    public string $period = '0';

    public function updated(string $name): void
    {
        if (in_array($name, ['search', 'status', 'period'], true)) {
            $this->resetPage();
        }
    }

    protected function dataFor(Administrator $actor): array
    {
        $search = str_replace(['%', '_', chr(92)], '', substr(trim($this->search), 0, 60));
        $outcomes = ['success' => 'Success', 'denied' => 'Denied', 'conflict' => 'Conflict'];
        $logs = $this->query()
            ->when($search !== '', fn ($q) => $q->where(fn ($where) => $where->where('audit.action', 'like', $search.'%')->orWhere('audit.correlation_id', $search)))
            ->when(isset($outcomes[$this->status]), fn ($q) => $q->where('audit.outcome', $this->status))
            ->when(in_array($this->period, ['7', '30', '90'], true), fn ($q) => $q->where('audit.created_at', '>=', now()->subDays((int) $this->period)))
            ->orderByDesc('audit.id')->paginate(25, ['audit.id', 'audit.created_at', 'actor.name', 'audit.action', 'audit.target',
                'audit.target_id', 'audit.reason', 'audit.outcome', 'audit.correlation_id']);

        return ['search' => 'Search event prefix or correlation ID', 'filters' => ['status' => ['Outcome', $outcomes]],
            'period' => true, 'allTime' => true, 'headings' => ['Recorded at', 'Administrator', 'Action', 'Target', 'Target ID', 'Outcome'],
            'rows' => $logs->getCollection()->map(fn ($row) => [$row->created_at, $row->name ?? 'System / console',
                AdminTrends::label($row->action), AdminTrends::label($row->target), $row->target_id, $row->outcome]),
            'recordKeys' => $logs->getCollection()->pluck('id')->all(), 'pagination' => $logs, 'rowActions' => ['auditDetail' => 'Details']];
    }

    public function auditDetailAction(): Action
    {
        return Action::make('auditDetail')->modalHeading('Audit event')->modalSubmitAction(false)->modalCancelActionLabel('Close')
            ->modalDescription(function (array $arguments): HtmlString {
                $this->actor();
                $row = $this->query()->where('audit.id', (int) ($arguments['record'] ?? 0))->firstOrFail(['audit.action', 'audit.reason', 'audit.correlation_id']);

                return new HtmlString('<dl><dt>Technical event</dt><dd>'.e($row->action).'</dd><dt>Reason</dt><dd>'.e($row->reason ?? '—').
                    '</dd><dt>Correlation ID</dt><dd>'.e($row->correlation_id).'</dd></dl>');
            });
    }

    private function query(): Builder
    {
        return DB::table('administrator_audits as audit')->leftJoin('administrators as actor', 'actor.id', '=', 'audit.administrator_id')
            ->when(static::MODERATION, fn ($q) => $q->whereIn('audit.target', ['moderation_case', 'moderation_appeal', 'account_restriction']));
    }
}
