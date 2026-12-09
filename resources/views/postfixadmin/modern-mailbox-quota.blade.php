@php
    $limit = (int) $row['quota'];
    $usage = $showUsage && isset($row['used_quota']) ? max(0, (int) $row['used_quota']) : null;
    $percent = $limit > 0 && $usage !== null ? min(100, 100 * $usage / $limit) : null;
    $unitInGb = max($usage ?? 0, $limit) >= 1024 * (int) \App\Support\Pfa\Config::read('quota_multiplier');
    $unit = $unitInGb ? 'GB' : 'MB';
    $formatQuota = static fn (int $bytes) => round(divide_quota($bytes) / ($unitInGb ? 1024 : 1), 2);
    $limitLabel = $limit === 0 ? '∞' : $formatQuota($limit).' '.$unit;
    $usageLabel = $usage === null ? $labels['unknown'] : $formatQuota($usage);
    $caption = $showUsage ? $usageLabel.' / '.$limitLabel : $limitLabel;
@endphp
@if ($limit < 0)
    {{ $labels['pOverview_disabled'] }}
@else
    @include('postfixadmin.quota-meter', [
        'modern' => true,
        'meterLabel' => $labels['pOverview_mailbox_quota'],
        'showTrack' => $limit > 0 && $showUsage,
        'details' => null,
    ])
@endif
