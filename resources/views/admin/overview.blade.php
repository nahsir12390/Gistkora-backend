<x-filament-panels::page>
    @php($data = $this->getAdminData())
    @if (isset($data['description']))
        <p class="gk-description">{{ $data['description'] }}</p>
    @endif
    @if (isset($data['pendingDeclarations']))
        <section class="gk-section">
            <h2>Declarations awaiting a case</h2>
            <p class="gk-description">Open a review case to begin investigating a declaration. Administrators cannot review their own accounts.</p>
            @include('admin.table', ['data' => $data['pendingDeclarations']])
        </section>
        <h2>Review cases</h2>
    @endif
    @include('admin.filters', ['data' => $data])

    @foreach ($data['metricGroups'] ?? (isset($data['metrics']) ? ['' => $data['metrics']] : []) as $group => $metrics)
        <section @class(['gk-section', 'gk-section-primary' => $loop->first])>
            @if ($group !== '') <h2>{{ $group }}</h2> @endif
            <dl class="gk-metrics">
                @foreach ($metrics as $label => $value)
                    <div class="gk-card">
                        <dt>
                            <x-filament::icon :icon="match (true) {
                                str_contains($label, 'Registration') => 'heroicon-o-user-plus',
                                str_contains($label, 'account') => 'heroicon-o-users',
                                str_contains($label, 'moderation'), str_contains($label, 'report') => 'heroicon-o-shield-check',
                                str_contains($label, 'communit') => 'heroicon-o-building-office-2',
                                default => 'heroicon-o-chart-bar',
                            }" />
                            {{ $label }}
                        </dt>
                        <dd>{{ is_numeric($value) ? number_format($value) : $value }}</dd>
                    </div>
                @endforeach
            </dl>
        </section>
        @if ($loop->first && !empty($data['charts']))
            <section class="gk-section" aria-label="Activity trends">
                <h2>Activity trends</h2>
                <div class="gk-charts">
                    @foreach ($data['charts'] as $chart)
                        @livewire(\App\Filament\Widgets\AdminTrend::class, ['series' => $chart, 'days' => $data['chartDays']], key($chart.'-'.$data['chartDays']))
                    @endforeach
                </div>
            </section>
        @endif
    @endforeach

    @foreach ($data['healthGroups'] ?? [] as $group => $services)
        <section class="gk-section">
            <h2>{{ $group }}</h2>
            <div class="gk-health">
                @foreach ($services as [$label, $state, $detail])
                    <article class="gk-health-card">
                        <header><h3>{{ $label }}</h3><x-admin.status :state="$state" /></header>
                        <p class="gk-muted">{{ $detail }}</p>
                    </article>
                @endforeach
            </div>
        </section>
    @endforeach

    @if (isset($data['matrix'])) @include('admin.permission-matrix', ['matrix' => $data['matrix']]) @endif
    @if (isset($data['rows'])) @include('admin.table', ['data' => $data]) @endif
</x-filament-panels::page>
