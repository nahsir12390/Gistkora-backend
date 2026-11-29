<?php

namespace App\Filament\Pages;

use App\Models\Administrator;
use App\Modules\Admin\AdminManagement;
use App\Modules\Admin\AdminRole;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Livewire\WithPagination;

final class Administrators extends AdminPage
{
    use WithPagination;

    protected const PERMISSION = 'administrators';

    protected static ?string $title = 'Administrators';

    protected static string|\UnitEnum|null $navigationGroup = 'Administration';

    protected function dataFor(Administrator $actor): array
    {
        $rows = DB::table('administrators')->orderByDesc('id')->paginate(25, ['id', 'name', 'email', 'role', 'active', 'created_at']);

        return ['headings' => ['ID', 'Name', 'Email', 'Role', 'Status', 'Provisioned'],
            'rows' => $rows->getCollection()->map(fn ($row) => [$row->id, $row->name, $row->email, AdminRole::LABELS[$row->role] ?? 'Unknown', $row->active ? 'Active' : 'Suspended', $row->created_at]),
            'pagination' => $rows, 'rowActions' => ['changeAccess' => 'Change access'], 'hideOwnAction' => $actor->id];
    }

    public function changeAccessAction(): Action
    {
        return Action::make('changeAccess')->requiresConfirmation()
            ->modalDescription('Saving a change revokes existing administrator sessions.')
            ->fillForm(function (array $arguments): array {
                $this->actor();

                return (array) DB::table('administrators')->where('id', (int) ($arguments['record'] ?? 0))->firstOrFail(['role', 'active']);
            })->schema([Select::make('role')->options(AdminRole::LABELS)->required(), Toggle::make('active')])
            ->action(function (array $data, array $arguments): void {
                $role = AdminRole::tryFrom($data['role']);
                abort_if($role === null, 422);
                app(AdminManagement::class)->change($this->actor(), (int) ($arguments['record'] ?? 0), $role, (bool) ($data['active'] ?? false));
                Notification::make()->success()->title('Administrator access updated')->send();
            });
    }
}
