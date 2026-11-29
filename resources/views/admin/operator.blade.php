@if ($operator = filament()->auth()->user())
    <div class="gk-operator">
        <span>{{ $operator->name }}</span>
        <small>{{ \App\Modules\Admin\AdminRole::LABELS[$operator->role] ?? 'Administrator' }}</small>
    </div>
@endif
