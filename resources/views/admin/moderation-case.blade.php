<x-filament-panels::page>
    @php($data = $this->getAdminData())
    @php($case = $data['case'])
    <section class="gk-summary gk-section">
        <h2>Case summary</h2>
        <dl>
            <div><dt>Report type</dt><dd>{{ \App\Modules\Admin\AdminTrends::label($case->type) }}</dd></div>
            <div><dt>Category</dt><dd>{{ \App\Modules\Admin\AdminTrends::label($case->category) }}</dd></div>
            <div><dt>Status</dt><dd><x-admin.status :state="$case->status" /></dd></div>
            <div><dt>Priority</dt><dd><x-admin.status :state="$case->priority" /></dd></div>
            <div><dt>Assignee</dt><dd>{{ $data['assigned'] ?? 'Unassigned' }}</dd></div>
            <div><dt>Reported</dt><dd>{{ $case->created_at }}</dd></div>
        </dl>
        @if ($data['triage'] || $data['note'] || $data['decision'])
            <div class="gk-detail-actions">
                @if ($data['triage']) <x-filament::button color="gray" wire:click="mountAction('triage', { record: {{ $case->id }} })">Triage</x-filament::button> @endif
                @if ($data['note']) <x-filament::button color="gray" wire:click="mountAction('note', { record: {{ $case->id }} })">Add internal note</x-filament::button> @endif
                @if ($data['decision']) <x-filament::button wire:click="mountAction('decision', { record: {{ $case->id }} })">Record decision</x-filament::button> @endif
            </div>
        @endif
    </section>
    <div class="gk-split">
        <section class="gk-summary gk-section">
            <h2>Case timeline</h2>
            <ol class="gk-timeline">
                @forelse ($data['timeline'] as $event)
                    <li><strong>{{ \App\Modules\Admin\AdminTrends::label($event->action) }}</strong>
                        <p class="gk-muted">{{ $event->created_at }} · {{ $event->name ?? 'System' }}</p>
                        @if ($event->reason !== null)<p>{{ $event->reason }}</p>@endif
                    </li>
                @empty
                    <li class="gk-muted">No timeline entries available to this reviewer.</li>
                @endforelse
            </ol>
        </section>
        <div class="gk-section">
            <section class="gk-summary gk-section">
                <h2>Evidence access</h2>
                @if ($data['evidence'])
                    <p class="gk-muted">Request access for an investigation or escalation review. Access is logged.</p>
                    <div><x-filament::button color="gray" icon="heroicon-o-lock-closed" wire:click="mountAction('evidence', { record: {{ $case->id }} })">Request evidence</x-filament::button></div>
                @else
                    <p class="gk-muted">Evidence access is restricted for this case or reviewer.</p>
                @endif
            </section>
            <section class="gk-summary gk-section">
                <h2>Decisions</h2>
                <ul class="gk-timeline">
                    @forelse ($data['decisions'] as $decision)
                        <li>{{ \App\Modules\Admin\AdminTrends::label($decision->action) }} <p class="gk-muted">{{ $decision->created_at }} · {{ \App\Modules\Admin\AdminTrends::label($decision->reason) }}</p></li>
                    @empty
                        <li class="gk-muted">No decisions available to this reviewer.</li>
                    @endforelse
                </ul>
            </section>
            <section class="gk-summary gk-section">
                <h2>Appeals</h2>
                <ul class="gk-timeline">
                    @forelse ($data['appeals'] as $appeal)
                        <li>Appeal #{{ $appeal->id }} · Decision #{{ $appeal->decision_id }} <x-admin.status :state="$appeal->status" /><p class="gk-muted">{{ $appeal->created_at }}</p></li>
                    @empty
                        <li class="gk-muted">No appeals available to this reviewer.</li>
                    @endforelse
                </ul>
            </section>
        </div>
    </div>
</x-filament-panels::page>
