@push('styles')
    <link rel="stylesheet" href="{{ asset('css/modern-dashboard.css') }}?v=3">
@endpush
<ul class="pfa-dashboard-grid list-unstyled mb-0">
    @foreach ([...$actions, [null, 'pMenu_logout', $logoutDescription ?? null]] as [$target, $title, $description])
        <li>
            @if ($target !== null)
                <a class="pfa-dashboard-tile text-decoration-none" href="{{ $target }}">
            @else
                <form class="h-100" method="post" action="{{ route($logoutRoute) }}">
                    @csrf
                    <button class="pfa-dashboard-tile text-start w-100" type="submit">
            @endif
                <i class="ti ti-{{ $target === null ? 'logout' : \App\Support\PortalNavigation::icon($title) }} text-primary fs-5 flex-shrink-0" aria-hidden="true"></i>
                <span>
                    <span class="d-block fw-semibold">{{ $labels[$title] }}</span>
                    @if ($description !== null)
                        <span class="pfa-dashboard-description d-block text-body-secondary">{{ $labels[$description] }}</span>
                    @endif
                </span>
            @if ($target !== null)
                </a>
            @else
                    </button>
                </form>
            @endif
        </li>
    @endforeach
</ul>
