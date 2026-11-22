@php
    $percent = (float) ($row['_'.$key.'_percent'] ?? -1);
    $caption = html_entity_decode((string) $value);
    $details = null;
    if ($key === 'total_quot' && isset($row['total_quota_used'])) {
        $details = $labels['quota_assigned'].': '.$caption."\n".$labels['quota_used'].': '.$row['total_quota_used'].' MB';
        $limit = (int) ($row['quota'] ?? -1);
        if (\App\Support\Pfa\Config::bool('used_quotas')) {
            if ($limit === 0) {
                $caption = $row['total_quota_used'].' / ∞';
            } elseif ($modernDomains && $limit > 0 && $percent >= 0) {
                $caption = $row['total_quota_used'].' / '.$limit;
            }
        }
    }
@endphp
@if ($modernDomains)
    @include('postfixadmin.modern-quota-meter', [
        'meterLabel' => $field['label'],
        'showTrack' => $percent >= 0,
        'percent' => $percent >= 0 ? $percent : null,
    ])
@elseif ($percent >= 0 || $details !== null)
    @include('postfixadmin.quota-meter', ['meterLabel' => $field['label'], 'borderless' => $percent < 0])
@else
    {{ $caption }}
@endif
