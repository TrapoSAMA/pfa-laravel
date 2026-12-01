@foreach ($indicators as $indicator)
    @if ($indicator['present'])
        @php($color = preg_match('/\A(?:[a-z]+|#[0-9a-f]{3,8})\z/i', $indicator['color']) ? $indicator['color'] : 'currentColor')
        <span class="d-inline-block me-1" title="{{ $indicator['label'] }}">
            <svg width="12" height="12" viewBox="0 0 12 12" role="img" aria-label="{{ $indicator['label'] }}">
                <rect width="12" height="12" rx="2" fill="{{ $color }}"></rect>
            </svg>
        </span>
    @elseif (! empty($reserveDisabled) && ($indicator['status'] ?? null) === 'disabled')
        <span class="d-inline-block me-1 invisible" aria-hidden="true">
            <svg width="12" height="12" viewBox="0 0 12 12"></svg>
        </span>
    @endif
@endforeach
