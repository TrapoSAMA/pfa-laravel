@php
    $details = [];
    if (!isset($fields['maxquota']) && isset($row['maxquota'])) {
        $maxQuota = match (true) {
            $row['maxquota'] < 0 => $labels['quota_not_managed'],
            (int) $row['maxquota'] === 0 => $labels['pOverview_unlimited'],
            default => $row['maxquota'].' MB',
        };
        $details[] = $labels['pAdminList_domain_maxquota'].': '.$maxQuota;
    }
    if (!isset($fields['password_expiry']) && isset($row['password_expiry'])) {
        $details[] = $labels['password_expiration'].': '.$row['password_expiry'];
    }
@endphp
<span class="modern-domain-name">
    <a href="{{ route('postfixadmin.admin.virtual', ['domain' => $value, 'tab' => 'all']) }}"
       @if ($details !== []) title="{{ implode("\n", $details) }}" @endif>{{ $value }}</a>
    @if (!empty($row['mfa'])) <span class="badge text-bg-success">{{ $labels['mfa'] }}</span> @endif
    @if (!empty($row['full_mailbox_count'])) <span class="text-danger">({{ $row['full_mailbox_count'] }})</span> @endif
    @if (!empty($routeCounts[$value]))
        @include('postfixadmin.route-warning', ['total' => $routeCounts[$value]])
    @endif
    @if ($dnsEnabled && isset($row['dns_active']) && !$row['dns_active'])
        <span class="ti ti-alert-triangle text-danger" role="img" aria-label="{{ $labels['dns_inactive'] }}" title="{{ $labels['dns_inactive'] }}"></span>
    @endif
</span>
