@php
    $total = (int) $row['mailbox_count'];
    $enabled = (int) $row['smtp_status'];
    $tooltip = sprintf($labels['smtp_domain_tooltip'], $enabled, $total);
    [$color, $status] = match (true) {
        $total === 0 => ['secondary', 'smtp_domain_empty'],
        $enabled === 0 => ['danger', 'smtp_domain_none'],
        $enabled === $total => ['success', 'smtp_domain_all'],
        default => ['warning', 'smtp_domain_some'],
    };
@endphp
<button type="button" class="btn btn-sm btn-{{ $color }}" data-domain-smtp-dialog="{{ $dialogId }}"
        title="{{ $tooltip }}"
        aria-haspopup="dialog" aria-controls="{{ $dialogId }}"
        aria-label="{{ $labels['smtp_active'] }} · {{ $labels[$status] }} · {{ $enabled }}/{{ $total }}">
    <span class="bi bi-envelope" aria-hidden="true"></span>
</button>
<dialog id="{{ $dialogId }}" class="p-0 border rounded shadow bg-body text-body"
        aria-labelledby="{{ $dialogId }}-title">
    <div class="d-flex align-items-center justify-content-between gap-3 p-3 border-bottom">
        <h2 class="h5 mb-0 text-break" id="{{ $dialogId }}-title">{{ $labels['smtp_active'] }} · {{ $row['domain'] }}</h2>
        <form method="dialog">
            <button type="submit" class="btn-close d-block" aria-label="{{ $labels['cancel'] }}" autofocus></button>
        </form>
    </div>
    <div class="p-3">
        <p class="mb-0">{{ $labels[$status] }} · {{ $enabled }}/{{ $total }}</p>
        @if ($total > 0 && $canUpdateDomainSmtp)
            <form class="d-flex flex-wrap gap-2 mt-3" method="post" action="{{ route('postfixadmin.admin.domain_smtp') }}"
                  data-domain-smtp-confirm="{{ $labels['smtp_domain_confirm'] }}">
                @csrf
                <input type="hidden" name="domain" value="{{ $row['domain'] }}">
                @if ($enabled < $total)
                    <button type="submit" name="enabled" value="1" class="btn btn-sm btn-outline-success">{{ $labels['smtp_domain_enable'] }}</button>
                @endif
                @if ($enabled > 0)
                    <button type="submit" name="enabled" value="0" class="btn btn-sm btn-outline-danger">{{ $labels['smtp_domain_disable'] }}</button>
                @endif
            </form>
        @endif
    </div>
</dialog>
