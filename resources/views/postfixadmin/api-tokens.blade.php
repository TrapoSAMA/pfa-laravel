@extends('postfixadmin.layout')

@section('content')
    @php
        $resources = [
            'domains' => 'pAdminMenu_domain', 'domain-aliases' => 'pOverview_alias_domain_aliases',
            'mailboxes' => 'mailboxes', 'aliases' => 'aliases', 'vacation' => 'pUsersMenu_vacation',
            'fetchmail' => 'pMenu_fetchmail', 'quotas' => 'pOverview_get_quota',
            'logs' => 'pMenu_viewlog', 'admins' => 'pAdminMenu_admin',
        ];
        $operations = ['read' => 'broadcast_view', 'create' => 'api_create', 'update' => 'edit', 'delete' => 'del'];
        $url = route('postfixadmin.admin.api_tokens');
    @endphp
    <div class="d-flex align-items-center gap-2 mb-3">
        <i class="ti ti-key fs-2 text-primary" aria-hidden="true"></i>
        <h1 class="page-title">{{ $labels['pMenu_api_tokens'] }}</h1>
        <span class="badge bg-blue-lt">{{ count($tokens) }}</span>
        @if ($docsEnabled)
            <a class="btn btn-outline-primary btn-sm ms-auto" href="{{ route('postfixadmin.admin.api_docs') }}">
                <i class="ti ti-book me-1" aria-hidden="true"></i> Swagger UI
            </a>
        @endif
    </div>
    <div class="mb-3">
        <label for="api-base-url" class="form-label">API URL</label>
        <div class="input-group">
            <input id="api-base-url" class="form-control font-monospace" readonly value="{{ route('api.v1.index') }}">
            <button type="button" id="copy-api-url" class="btn btn-outline-primary" hidden>
                <i class="ti ti-copy me-1" aria-hidden="true"></i>{{ $labels['copy'] }}
            </button>
        </div>
    </div>
    <script src="{{ asset('js/api-tokens.js') }}" defer></script>
    @if ($secret !== null)
        <section class="card border-success mb-3" aria-live="polite">
            <div class="card-body">
                <label for="issued-token" class="form-label">{{ $labels['api_once'] }}</label>
                <div class="input-group">
                    <input id="issued-token" class="form-control font-monospace" readonly autocomplete="off" value="{{ $secret }}">
                    <button type="button" id="copy-token" class="btn btn-primary" hidden>
                        <i class="ti ti-copy me-1" aria-hidden="true"></i>{{ $labels['copy'] }}
                    </button>
                </div>
            </div>
        </section>
    @endif
    @if ($error)
        <div class="alert alert-danger" role="alert">{{ $error }}</div>
    @endif
    @if ($tokens)
        <section class="card mb-3">
            <div class="table-responsive">
                <table class="table table-vcenter card-table">
                    <thead><tr>
                        @foreach (['name', 'created', 'api_last_used', 'password_expiration_on', 'pViewlog_action'] as $key)
                            <th scope="col">{{ $labels[$key] }}</th>
                        @endforeach
                    </tr></thead>
                    <tbody>
                        @foreach ($tokens as $token)
                            <tr>
                                <td>
                                    <strong class="text-break">{{ $token->name }}</strong>
                                    @if ($token->allowed_ips)
                                        <div class="small text-secondary text-break">{{ $token->allowed_ips }}</div>
                                    @endif
                                    <details class="mt-1">
                                        <summary class="text-secondary">{{ $labels['api_permissions'] }} ({{ count($token->abilities ?? []) }})</summary>
                                        @foreach ($token->abilities ?? [] as $ability)
                                            <div><code>{{ $ability }}</code></div>
                                        @endforeach
                                    </details>
                                </td>
                                <td>{{ $token->created_at?->format('Y-m-d H:i') }}</td>
                                <td>
                                    {{ $token->last_used_at?->format('Y-m-d H:i') ?? '—' }}
                                    @isset($addresses[$token->id])
                                        <div class="small text-secondary text-break">IP {{ $addresses[$token->id] }}</div>
                                    @endisset
                                </td>
                                <td><span @class(['badge', 'bg-red-lt' => $token->expires_at?->isPast(), 'bg-green-lt' => ! $token->expires_at?->isPast()])>{{ $token->expires_at?->format('Y-m-d H:i') ?? '—' }}</span></td>
                                <td>
                                    <form method="post" action="{{ $url }}" class="d-flex gap-2 align-items-center">
                                        @csrf
                                        <input type="hidden" name="id" value="{{ $token->id }}">
                                        <select class="form-select form-select-sm w-auto" name="days" aria-label="{{ $labels['reply_days'] }}">
                                            @foreach ([7, 30, 60, $maxDays] as $days)
                                                <option @selected($days === 30) value="{{ $days }}">{{ $days }} {{ $labels['reply_days'] }}</option>
                                            @endforeach
                                        </select>
                                        @if ($requiresTotp)
                                            <input class="form-control form-control-sm w-auto" name="fTOTP_code" autocomplete="one-time-code" inputmode="numeric" pattern="[0-9]{6}" size="8" maxlength="6" placeholder="TOTP" aria-label="{{ $labels['pTOTP_confirm'] }}" required>
                                        @endif
                                        <button class="btn btn-sm btn-outline-primary"  name="action" value="renew" data-delete-confirm="{{ $labels['api_replace'] }}">{{ $labels['api_renew'] }}</button>
                                        <button class="btn btn-sm btn-outline-danger" formnovalidate name="action" value="revoke" data-delete-confirm="{{ $labels['confirm'] }} {{ $token->name }}">{{ $labels['pTotp_exceptions_revoke'] }}</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <form method="post" action="{{ $url }}" class="card-footer text-end">
                @csrf
                <button type="submit" name="action" value="revoke_all" class="btn btn-sm btn-outline-danger"
                        data-delete-confirm="{{ $labels['api_revoke_all'] }}?">
                    {{ $labels['api_revoke_all'] }}
                </button>
            </form>
        </section>
    @endif
    <details class="card" @if (!$tokens || $error) open @endif>
        <summary class="card-header text-primary fw-semibold"><i class="ti ti-plus me-2" aria-hidden="true"></i>{{ $labels['generate'] }}</summary>
        <form method="post" action="{{ $url }}">
            @csrf
            <input type="hidden" name="form_id" value="{{ $formId }}">
            <div class="card-body row g-3">
                <div class="col-md-8">
                    <label class="form-label" for="token-name">{{ $labels['name'] }}</label>
                    <input class="form-control" id="token-name" name="name" required maxlength="100" autocomplete="off">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="token-days">{{ $labels['reply_days'] }} (1–{{ $maxDays }})</label>
                    <input class="form-control" type="number" id="token-days" name="days" value="30" min="1" max="{{ $maxDays }}" required>
                </div>
                <div class="col-md-8">
                    <label class="form-label" for="allowed-ips">{{ $labels['pTotp_exceptions_address'] }} / CIDR</label>
                    <input class="form-control" id="allowed-ips" name="allowed_ips" maxlength="2048" autocomplete="off" placeholder="192.0.2.1, 198.51.100.0/24, 2001:db8::/64">
                </div>
                @if ($requiresTotp)
                    <div class="col-md-4">
                        <label class="form-label" for="token-totp">{{ $labels['pTOTP_confirm'] }} (TOTP)</label>
                        <input class="form-control" id="token-totp" name="fTOTP_code" autocomplete="one-time-code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required>
                    </div>
                @endif
            </div>
            <div class="table-responsive">
                <table class="table table-vcenter card-table">
                    <thead><tr>
                        <th scope="col">{{ $labels['api_permissions'] }}</th>
                        @foreach ($operations as $label)
                            <th class="text-center" scope="col">{{ $labels[$label] }}</th>
                        @endforeach
                    </tr></thead>
                    <tbody>
                        @foreach ($resources as $resource => $title)
                            @continue(!in_array($resource.':read', $available, true))
                            <tr>
                                <th scope="row">{{ $labels[$title] }}</th>
                                @foreach ($operations as $operation => $label)
                                    @php($ability = $resource.':'.$operation)
                                    <td class="text-center">
                                        @if (in_array($ability, $available, true))
                                            <input type="checkbox" class="form-check-input m-0" name="abilities[]" value="{{ $ability }}"
                                                aria-label="{{ $labels[$title] }} · {{ $labels[$label] }}">
                                        @else
                                            <span class="text-secondary">—</span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="card-footer d-flex justify-content-end gap-2">
                <a class="btn btn-secondary" href="{{ route('postfixadmin.admin.main') }}">{{ $labels['exit'] }}</a>
                <button class="btn btn-primary" name="action" value="create"><i class="ti ti-key me-2" aria-hidden="true"></i>{{ $labels['generate'] }}</button>
            </div>
        </form>
    </details>
@endsection
