@props(['state'])
@php
    $state = (string) $state;
    $value = strtolower($state);
    $color = match ($value) {
        'available', 'active', 'enabled', 'success', 'accepted', 'resolved', 'verified', 'approved' => 'success',
        'pending', 'review_required', 'review required', 'self-declared · review required', 'awaiting_information', 'high', 'conflict', 'read-only' => 'warning',
        'critical', 'restricted', 'suspended', 'closed', 'rejected', 'unavailable', 'failed', 'denied', 'escalated' => 'danger',
        'configured', 'not verified', 'unverified', 'under_review', 'assigned', 'submitted', 'public', 'open', 'self-declared adult' => 'info',
        default => 'gray',
    };
@endphp
<x-filament::badge :color="$color">{{ \App\Modules\Admin\AdminTrends::label($state) }}</x-filament::badge>
