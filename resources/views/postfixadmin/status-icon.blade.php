@php
    $enabled = in_array($status, [1, '1', true, 't'], true);
    $icon = $statusKey === 'mfa'
        ? ($enabled ? 'ti-shield-check' : 'ti-shield-off')
        : ($enabled ? 'ti-check' : 'ti-x');
    $statusLabel = $statusCaption.': '.$labels[$enabled ? 'YES' : 'NO'];
@endphp
<span @class(['badge rounded-pill fs-5', 'text-bg-success' => $enabled, 'text-bg-secondary' => ! $enabled])
      role="img" aria-label="{{ $statusLabel }}" title="{{ $statusLabel }}">
    <i class="ti {{ $icon }}" aria-hidden="true"></i>
</span>
