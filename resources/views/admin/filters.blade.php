@if (isset($data['search']) || isset($data['period']) || isset($data['status']) || !empty($data['filters']))
    <div class="gk-filters" aria-label="View filters">
        @if (isset($data['search']))
            <label class="gk-search">{{ $data['search'] }}<x-filament::input.wrapper prefix-icon="heroicon-o-magnifying-glass">
                <x-filament::input type="search" maxlength="60" wire:model.live.debounce.350ms="search" />
            </x-filament::input.wrapper></label>
        @endif
        @php($filters = $data['filters'] ?? [])
        @if (isset($data['status'])) @php($filters = ['status' => ['Status', $data['status']], ...$filters]) @endif
        @if (isset($data['eligibility'])) @php($filters['eligibility'] = ['Eligibility status', $data['eligibility']]) @endif
        @foreach ($filters as $field => [$label, $choices])
            <label>{{ $label }}<x-filament::input.wrapper><x-filament::input.select wire:model.live="{{ $field }}">
                <option value="">{{ $data['filterDefaults'][$field] ?? 'All' }}</option>
                @foreach ($choices as $value => $option)
                    <option value="{{ $value }}">{{ $option }}</option>
                @endforeach
            </x-filament::input.select></x-filament::input.wrapper></label>
        @endforeach
        @if (isset($data['period']))
            <label>Date range<x-filament::input.wrapper><x-filament::input.select wire:model.live="period">
                @if ($data['allTime'] ?? false) <option value="0">All time</option> @endif
                <option value="7">Last 7 days</option>
                <option value="30">Last 30 days</option>
                <option value="90">Last 90 days</option>
            </x-filament::input.select></x-filament::input.wrapper></label>
        @endif
    </div>
@endif
