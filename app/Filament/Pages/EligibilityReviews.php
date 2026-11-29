<?php

namespace App\Filament\Pages;

use App\Models\Administrator;
use App\Modules\Safety\Moderation\Cases;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;

final class EligibilityReviews extends ModerationQueue
{
    protected const MODE = 'eligibility';

    protected const PERMISSION = 'moderation.eligibility';

    protected static ?string $title = 'Eligibility reviews';

    protected function dataFor(Administrator $actor): array
    {
        $declarations = DB::table('adult_eligibility_events as declaration')
            ->join('users as account', 'account.id', '=', 'declaration.user_id')
            ->where('account.adult_eligibility_status', 'review_required')
            ->where('declaration.reason', 'self_declared_adult')
            ->where('declaration.id', function ($query) {
                $query->from('adult_eligibility_events as latest')->selectRaw('MAX(latest.id)')
                    ->whereColumn('latest.user_id', 'declaration.user_id')
                    ->whereIn('latest.reason', ['self_declared_adult', 'self_declared_underage']);
            })
            ->whereNotExists(fn ($query) => $query->from('moderation_cases')->selectRaw('1')
                ->where('source', 'eligibility')->whereColumn('report_id', 'declaration.id'))
            ->orderBy('declaration.id')
            ->paginate(25, ['account.id', 'account.email', 'declaration.created_at'], 'pendingDeclarations');

        $own = $declarations->first(fn ($row) => strcasecmp($row->email, $actor->email) === 0);

        return parent::dataFor($actor) + ['pendingDeclarations' => [
            'headings' => ['Account ID', 'Submitted', 'Status'],
            'rows' => $declarations->getCollection()->map(fn ($row) => [
                $row->id, $row->created_at, 'review_required',
            ]),
            'rowActions' => ['reviewDeclaration' => 'Open review case'],
            'hideOwnAction' => $own?->id,
            'pagination' => $declarations,
            'empty' => 'No declarations are waiting for a case.',
        ]];
    }

    public function reviewDeclarationAction(): Action
    {
        return Action::make('reviewDeclaration')->label('Open review case')->requiresConfirmation()
            ->action(function (array $arguments): void {
                app(Cases::class)->openEligibility($this->actor(), (int) ($arguments['record'] ?? 0));
                Notification::make()->success()->title('Eligibility case available')->send();
            });
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('openEligibility')->label('Review a declaration')->requiresConfirmation()
                ->schema([TextInput::make('user_id')->label('Account ID')->integer()->minValue(1)->required()])
                ->action(function (array $data): void {
                    app(Cases::class)->openEligibility($this->actor(), (int) $data['user_id']);
                    Notification::make()->success()->title('Eligibility case available')->send();
                }),
        ];
    }
}
