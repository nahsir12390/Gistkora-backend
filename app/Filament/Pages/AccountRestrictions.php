<?php

namespace App\Filament\Pages;

use App\Models\Administrator;
use Illuminate\Support\Facades\DB;
use Livewire\WithPagination;

final class AccountRestrictions extends AdminPage
{
    use WithPagination;

    protected const PERMISSION = 'moderation.reinstate';

    protected static ?string $title = 'Account restrictions';

    protected static string|\UnitEnum|null $navigationGroup = 'Safety and moderation';

    protected function dataFor(Administrator $actor): array
    {
        $rows = DB::table('account_restrictions as restriction')->join('moderation_decisions as decision', 'decision.id', '=', 'restriction.decision_id')
            ->whereNotExists(fn ($q) => $q->from('moderation_conflicts')->where('administrator_id', $actor->id)->whereColumn('case_id', 'decision.case_id')->selectRaw('1'))
            ->orderByDesc('restriction.id')
            ->paginate(25, ['decision.case_id', 'restriction.user_id', 'decision.reason', 'restriction.created_at', 'restriction.expires_at', 'restriction.ended_at']);

        return ['headings' => ['Case', 'Account', 'Reason', 'Started', 'Expires', 'Ended'],
            'description' => 'Review the linked case and its timeline before reinstatement.',
            'rows' => $rows->getCollection()->map(fn ($row) => array_values((array) $row)), 'pagination' => $rows];
    }
}
