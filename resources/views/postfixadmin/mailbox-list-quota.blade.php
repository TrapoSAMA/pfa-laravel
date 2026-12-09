@php
    $limit = (int) $row['quota'];
    $usage = isset($row['used_quota']) ? divide_quota($row['used_quota']) : null;
@endphp
@if ($limit < 0)
    {{ $labels['pOverview_disabled'] }}
@elseif ($limit === 0 || $showUsage)
    @php
        $caption = $limit === 0 ? '∞' : divide_quota($limit);
        if ($showUsage) {
            $caption = ($usage ?? $labels['unknown']).' / '.$caption;
        }
        $percent = $limit > 0 && $usage !== null
            ? max(0, round(100 * $usage / max(1, divide_quota($limit))))
            : -1;
    @endphp
    @include('postfixadmin.quota-meter', [
        'modern' => false,
        'meterLabel' => $labels['pOverview_mailbox_quota'],
        'showTrack' => $percent >= 0,
        'details' => null,
    ])
@else
    {{ divide_quota($limit) }}
@endif
