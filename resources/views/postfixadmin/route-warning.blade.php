@php
    $warningId = 'route-warning-'.Illuminate\Support\Str::uuid();
    $warningText = $labels['route_missing_local'].($total === null ? '' : ' ('.$total.')');
@endphp
<button type="button" class="d-inline-flex align-items-center gap-1 p-0 border-0 bg-transparent text-warning text-nowrap align-middle lh-1"
        popovertarget="{{ $warningId }}" title="{{ $warningText }}" aria-label="{{ $warningText }}">
    <span class="ti ti-alert-triangle" aria-hidden="true"></span>@if ($total !== null){{ $total }}@endif
</button>
<span id="{{ $warningId }}" popover class="border rounded shadow p-2">{{ $warningText }}</span>
