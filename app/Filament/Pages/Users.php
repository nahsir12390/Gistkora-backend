<?php

namespace App\Filament\Pages;

use App\Models\Administrator;
use App\Modules\Admin\AdminAudit;
use Filament\Actions\Action;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Livewire\WithPagination;

final class Users extends AdminPage
{
    use WithPagination;

    protected const PERMISSION = 'users';

    protected static ?string $title = 'Users';

    protected static string|\UnitEnum|null $navigationGroup = 'Platform management';

    public string $search = '';

    public string $status = '';

    public string $eligibility = '';

    public string $period = '0';

    public string $sort = '';

    public function updated(string $name): void
    {
        if (in_array($name, ['search', 'status', 'eligibility', 'period', 'sort'], true)) {
            $this->resetPage();
        }
    }

    protected function dataFor(Administrator $actor): array
    {
        $search = str_replace(['%', '_', chr(92)], '', mb_substr(trim($this->search), 0, 40));
        $states = ['active' => 'Active', 'suspended' => 'Suspended'];
        $eligibility = ['pending' => 'Undeclared or pending', 'self_declared' => 'Self-declared adult', 'review_required' => 'Review required', 'verified' => 'Verified', 'rejected' => 'Rejected'];
        $users = DB::table('users')->leftJoin('user_profiles', 'user_profiles.user_id', '=', 'users.id')
            ->when($search !== '', fn ($query) => $query->where(fn ($q) => $q->where('user_profiles.username', 'like', $search.'%')
                ->when(ctype_digit($search) && strlen($search) <= 18, fn ($match) => $match->orWhere('users.id', (int) $search))))
            ->when(isset($states[$this->status]), fn ($query) => $query->where('users.account_status', $this->status))
            ->when(isset($eligibility[$this->eligibility]), fn ($query) => match ($this->eligibility) {
                'self_declared' => $query->where('users.age_declaration', 'self_declared_adult')
                    ->whereNotIn('users.adult_eligibility_status', ['verified', 'rejected', 'ineligible']),
                'rejected' => $query->where(fn ($scope) => $scope->where('users.age_declaration', 'underage')
                    ->orWhereIn('users.adult_eligibility_status', ['rejected', 'ineligible'])),
                default => $query->where('users.age_declaration', '<>', 'underage')->where('users.adult_eligibility_status', $this->eligibility),
            })
            ->when(in_array($this->period, ['7', '30', '90'], true), fn ($query) => $query->where('users.created_at', '>=', now()->subDays((int) $this->period)))
            ->when($this->sort === 'username', fn ($query) => $query->orderByRaw('user_profiles.username IS NULL')->orderBy('user_profiles.username'))
            ->orderBy('users.id', $this->sort === 'oldest' ? 'asc' : 'desc')
            ->paginate(25, ['users.id', 'user_profiles.username', 'user_profiles.display_name',
                'users.account_status', 'users.adult_eligibility_status', 'users.created_at', 'users.age_declaration']);

        return ['search' => 'Search by ID or username', 'status' => $states, 'eligibility' => $eligibility,
            'filters' => ['sort' => ['Sort', ['oldest' => 'Oldest accounts first', 'username' => 'Username A–Z']]], 'filterDefaults' => ['sort' => 'Newest accounts first'],
            'period' => true, 'allTime' => true, 'headings' => ['User ID', 'Username', 'Display name', 'Account status', 'Eligibility status', 'Registered'],
            'rows' => $users->getCollection()->map(fn ($row) => [$row->id, $row->username, $row->display_name,
                $row->account_status, $this->eligibilityLabel($row), $row->created_at]), 'pagination' => $users,
            'rowActions' => ['userDetail' => 'Details', ...($actor->allows('eligibility') ? ['history' => 'Eligibility history'] : [])]];
    }

    public function userDetailAction(): Action
    {
        return Action::make('userDetail')->modalHeading('Account details')->modalSubmitAction(false)->modalCancelActionLabel('Close')
            ->modalDescription(function (array $arguments): HtmlString {
                $this->actor();
                $row = DB::table('users')->leftJoin('user_profiles', 'user_profiles.user_id', '=', 'users.id')
                    ->where('users.id', (int) ($arguments['record'] ?? 0))->firstOrFail(['users.id', 'users.account_status',
                        'users.adult_eligibility_status', 'users.age_declaration', 'users.created_at', 'user_profiles.username', 'user_profiles.display_name']);
                $fields = ['Account ID' => $row->id, 'Display name' => $row->display_name, 'Username' => $row->username,
                    'Account status' => ucfirst($row->account_status), 'Eligibility' => $this->eligibilityLabel($row), 'Registered' => $row->created_at];

                return new HtmlString('<dl>'.collect($fields)->map(fn ($value, $label) => '<dt>'.e($label).'</dt><dd>'.e($value ?? '—').'</dd>')->implode('').'</dl>');
            });
    }

    private function eligibilityLabel(object $row): string
    {
        if ($row->age_declaration === 'underage') {
            return 'Restricted';
        }

        return match ($row->adult_eligibility_status) {
            'verified' => 'Verified',
            'rejected', 'ineligible' => 'Rejected',
            'review_required' => $row->age_declaration === 'self_declared_adult' ? 'Self-declared · review required' : 'Review required',
            default => $row->age_declaration === 'self_declared_adult' ? 'Self-declared adult' : 'Undeclared or pending',
        };
    }

    public function historyAction(): Action
    {
        return Action::make('history')->visible(fn () => $this->actor()->allows('eligibility'))
            ->modalHeading('Eligibility history summary')->modalSubmitAction(false)->modalCancelActionLabel('Close')
            ->modalDescription(function (array $arguments): string {
                $actor = $this->actor();
                abort_unless($actor->allows('eligibility'), 403);
                $id = (int) ($arguments['record'] ?? 0);
                abort_unless(DB::table('users')->where('id', $id)->exists(), 404);
                $count = DB::table('adult_eligibility_events')->where('user_id', $id)->count();
                app(AdminAudit::class)->record($actor, 'user.eligibility_summary_viewed', 'user', $id);

                return "User #{$id} has {$count} eligibility history entries.";
            });
    }
}
