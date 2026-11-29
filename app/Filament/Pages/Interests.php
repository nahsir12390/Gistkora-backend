<?php

namespace App\Filament\Pages;

use App\Models\Administrator;
use App\Modules\Admin\AdminCatalog;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Livewire\WithPagination;

final class Interests extends AdminPage
{
    use WithPagination;

    protected const PERMISSION = 'interests';

    protected static ?string $title = 'Interests';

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
        $search = str_replace(['%', '_', chr(92)], '', mb_substr(trim($this->search), 0, 60));
        $rows = DB::table('interests')->select('id', 'slug', 'name', 'active')
            ->when($search !== '', fn ($q) => $q->where(fn ($match) => $match->where('name', 'like', $search.'%')->orWhere('slug', 'like', $search.'%')))
            ->when(in_array($this->status, ['active', 'inactive'], true), fn ($q) => $q->where('active', $this->status === 'active'))
            ->selectSub(DB::table('profile_interest')->whereColumn('interest_id', 'interests.id')->selectRaw('COUNT(*)'), 'profiles')
            ->selectSub(DB::table('dating_preference_interest')->whereColumn('interest_id', 'interests.id')->selectRaw('COUNT(*)'), 'preferences')
            ->orderBy('name')->orderBy('id')->paginate(25);

        return ['search' => 'Search labels or slugs', 'status' => ['active' => 'Active', 'inactive' => 'Inactive'],
            'headings' => ['ID', 'Slug', 'Label', 'Status', 'Profiles', 'Dating preferences'],
            'rows' => $rows->getCollection()->map(fn ($row) => [$row->id, $row->slug, $row->name, $row->active ? 'Active' : 'Inactive', $row->profiles, $row->preferences]),
            'pagination' => $rows, 'rowActions' => ['editInterest' => 'Edit']];
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('createInterest')->label('Add interest')->visible(fn () => $this->actor()->allows('interest.write'))
            ->schema([TextInput::make('slug')->required()->maxLength(64), TextInput::make('name')->label('Display label')->required()->maxLength(100)])
            ->action(function (array $data): void {
                app(AdminCatalog::class)->interest($this->actor(), null, $data['name'], true, $data['slug']);
                Notification::make()->success()->title('Interest created')->send();
            })];
    }

    public function editInterestAction(): Action
    {
        return Action::make('editInterest')->requiresConfirmation()->visible(fn () => $this->actor()->allows('interest.write'))
            ->fillForm(function (array $arguments): array {
                $this->actor();

                return (array) DB::table('interests')->where('id', (int) ($arguments['record'] ?? 0))->firstOrFail(['name', 'active']);
            })->schema([TextInput::make('name')->label('Display label')->required()->maxLength(100), Toggle::make('active')])
            ->action(function (array $data, array $arguments): void {
                app(AdminCatalog::class)->interest($this->actor(), (int) ($arguments['record'] ?? 0), $data['name'], (bool) ($data['active'] ?? false));
                Notification::make()->success()->title('Interest saved')->send();
            });
    }
}
