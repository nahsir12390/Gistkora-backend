<div class="gk-loading" role="status"><span wire:loading.delay>Updating results…</span></div>
<div class="gk-table" role="region" aria-label="{{ $this->getTitle() }} results" tabindex="0">
    <table>
        <thead><tr>
            @foreach ($data['headings'] as $heading) <th scope="col">{{ $heading }}</th> @endforeach
            @if (!empty($data['rowActions'])) <th scope="col">Actions</th> @endif
        </tr></thead>
        <tbody>
            @forelse ($data['rows'] as $row)
                <tr>
                    @foreach ($row as $index => $cell)
                        @php
                            $heading = $data['headings'][$index] ?? '';
                        @endphp
                        <td>
                            @if ($index === 0 && isset($data['rowLinkPage']))
                                <a class="gk-action-link" href="{{ $data['rowLinkPage']::getUrl(['case' => $cell]) }}">#{{ $cell }}</a>
                            @elseif ($cell !== null && in_array($heading, ['Status','Priority','Account status','Eligibility status','Configured','Effective','Visibility','Outcome','Activity'], true))
                                <x-admin.status :state="$cell" />
                            @elseif ($cell !== null && in_array($heading, ['Recorded at','Registered','Submitted','Provisioned','Reported'], true))
                                <span class="gk-time">{{ $cell }}</span>
                            @else
                                {{ $cell ?? '—' }}
                            @endif
                        </td>
                    @endforeach
                    @if (!empty($data['rowActions']))
                        <td class="gk-actions">
                            @php
                                $record = $data['recordKeys'][$loop->index] ?? $row[0];
                                $actions = ($data['hideOwnAction'] ?? null) === $record ? [] : $data['rowActions'];
                                if (isset($data['pendingAction']) && ($row[2] ?? null) !== 'pending') unset($actions[$data['pendingAction']]);
                            @endphp
                            @if (count($actions) > 2)
                                <x-filament::dropdown placement="bottom-end" :teleport="true">
                                    <x-slot name="trigger">
                                        <x-filament::button size="sm" color="gray" icon="heroicon-o-ellipsis-horizontal" aria-label="Actions for record {{ $record }}">Actions</x-filament::button>
                                    </x-slot>
                                    <x-filament::dropdown.list>
                                        @foreach ($actions as $action => $label)
                                            <x-filament::dropdown.list.item wire:click="mountAction('{{ $action }}', { record: '{{ $record }}' })">{{ $label }}</x-filament::dropdown.list.item>
                                        @endforeach
                                    </x-filament::dropdown.list>
                                </x-filament::dropdown>
                            @else
                                @foreach ($actions as $action => $label)
                                    <x-filament::button size="sm" color="gray" wire:click="mountAction('{{ $action }}', { record: '{{ $record }}' })">{{ $label }}</x-filament::button>
                                @endforeach
                            @endif
                        </td>
                    @endif
                </tr>
            @empty
                <tr><td class="gk-empty" colspan="{{ count($data['headings']) + (int) !empty($data['rowActions']) }}">
                    <x-filament::icon icon="heroicon-o-inbox" />
                    {{ $data['empty'] ?? 'No records match this view.' }}
                </td></tr>
            @endforelse
        </tbody>
    </table>
</div>
@if (isset($data['pagination']) && $data['pagination']->hasPages())
    <nav class="gk-pagination" aria-label="Results pages">
        <span>{{ $data['pagination']->firstItem() }}–{{ $data['pagination']->lastItem() }} of {{ $data['pagination']->total() }} results</span>
        <div class="gk-pagination-controls">
            <x-filament::button color="gray" size="sm" wire:click="previousPage('{{ $data['pagination']->getPageName() }}')" :disabled="$data['pagination']->onFirstPage()">Previous</x-filament::button>
            <x-filament::button color="gray" size="sm" wire:click="nextPage('{{ $data['pagination']->getPageName() }}')" :disabled="!$data['pagination']->hasMorePages()">Next</x-filament::button>
        </div>
    </nav>
@endif
