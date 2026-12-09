@php
    $level = match (true) {
        $percent > (int) \App\Support\Pfa\Config::read('quota_level_high_pct') => 'high',
        $percent > (int) \App\Support\Pfa\Config::read('quota_level_med_pct') => 'mid',
        default => 'low',
    };
    $meterClass = $modern ? 'pfa-modern-quota-'.$level : 'pfa-quota-'.$level;
@endphp
@if ($modern)
    <div class="pfa-modern-quota" @isset($details) title="{{ $details }}" @endisset>
    @if ($showTrack)
        <div class="pfa-modern-quota-track" @if ($percent === null) aria-hidden="true" @endif>
    @endif
@else
    <span @class(['quota_bar', 'pfa-domain-quota', 'quota_no_border' => $borderless ?? false])
          @isset($details) title="{{ $details }}" @endisset>
@endif
@if ($showTrack && $percent !== null)
    <meter class="pfa-quota-meter {{ $meterClass }}" min="0" max="100" value="{{ min(100, $percent) }}"
           aria-label="{{ $meterLabel }}" aria-valuetext="{{ $caption }}">{{ $modern ? $caption : '' }}</meter>
@endif
@if ($modern)
    @if ($showTrack)
        </div>
    @endif
    <span class="text-nowrap">{{ $caption }}</span>
    </div>
@else
    <span @class(['quota_label', 'quota_text_'.$level => $showTrack])>{{ $caption }}</span>
    </span>
@endif
