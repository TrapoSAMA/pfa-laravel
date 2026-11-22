@php
    $level = match (true) {
        $percent > (int) \App\Support\Pfa\Config::read('quota_level_high_pct') => 'high',
        $percent > (int) \App\Support\Pfa\Config::read('quota_level_med_pct') => 'mid',
        default => 'low',
    };
@endphp
<span @class(['quota_bar', 'pfa-domain-quota', 'quota_no_border' => $borderless ?? false])
      @isset($details) title="{{ $details }}" @endisset>
    @if ($percent >= 0)
        <meter class="pfa-quota-meter pfa-quota-{{ $level }}" min="0" max="100" value="{{ min(100, $percent) }}"
               aria-label="{{ $meterLabel }}" aria-valuetext="{{ $caption }}"></meter>
    @endif
    <span @class(['quota_label', 'quota_text_'.$level => $percent >= 0])>{{ $caption }}</span>
</span>
