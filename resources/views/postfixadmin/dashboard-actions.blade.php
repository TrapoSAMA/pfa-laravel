<div class="table-responsive">
    <table class="table pfa-dashboard-actions">
        <tbody>
            @foreach ($actions as [$target, $title, $description])
                <tr>
                    <td>
                        <a class="btn btn-primary text-start w-100" href="{{ $target }}">
                            <i class="bi bi-{{ \App\Support\PortalNavigation::icon($title) }} me-1" aria-hidden="true"></i>
                            {{ $labels[$title] }}
                        </a>
                    </td>
                    <td>
                        @if ($description !== null)
                            {{ $labels[$description] }}
                        @endif
                    </td>
                </tr>
            @endforeach
            <tr>
                <td>
                    <form method="post" action="{{ route($logoutRoute) }}">
                        @csrf
                        <button class="btn btn-primary text-start w-100" type="submit">
                            <i class="bi bi-box-arrow-right me-1" aria-hidden="true"></i> {{ $labels['pMenu_logout'] }}
                        </button>
                    </form>
                </td>
                <td>{{ isset($logoutDescription) ? $labels[$logoutDescription] : '' }}</td>
            </tr>
        </tbody>
    </table>
</div>
