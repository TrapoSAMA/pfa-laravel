@php
    $never = mailbox_password_expiration_is_never($row['password_expiry'], $row['domain_expiry']);
    $timestamp = strtotime((string) $row['password_expiry']);
    $expired = !$never && $timestamp !== false && $timestamp <= time();
    $date = $timestamp === false ? $row['password_expiry'] : date('Y-m-d H:i', $timestamp);
    $description = match (true) {
        $never => $labels['password_expiration_never'],
        $expired => $labels['pStatus_expired'].$date,
        default => $labels['password_expiration_on'].' '.$date,
    };
@endphp
<span @class(['ti', 'ti-key text-secondary' => $never, 'ti-key-filled text-danger' => $expired,
              'ti-key-filled text-success' => !$never && !$expired])
      role="img" aria-label="{{ $description }}" title="{{ $description }}"></span>
