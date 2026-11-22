@php
    $level = match (true) {
        $percent > (int) \App\Support\Pfa\Config::read('quota_level_high_pct') => 'high',
        $percent > (int) \App\Support\Pfa\Config::read('quota_level_med_pct') => 'mid',
        default => 'low',
    };
@endphp
<div class="pfa-modern-quota" @isset($details) title="{{ $details }}" @endisset>
    @if ($showTrack)
        <div class="pfa-modern-quota-track" @if ($percent === null) aria-hidden="true" @endif>
            @if ($percent !== null)
                <meter class="pfa-quota-meter pfa-modern-quota-{{ $level }}" min="0" max="100" value="{{ min(100, $percent) }}"
                       aria-label="{{ $meterLabel }}" aria-valuetext="{{ $caption }}">{{ $caption }}</meter>
            @endif
        </div>
    @endif
    <span class="text-nowrap">{{ $caption }}</span>
</div>
