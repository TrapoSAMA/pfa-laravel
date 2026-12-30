{{-- Derived from Postfix Admin templates/editform.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@if (($allowNewDomainAliasSource ?? false) || ($canSwitchToDomainAlias ?? false))
    @push('styles')
        <link rel="stylesheet" href="{{ asset('css/domain-alias-source.css') }}?v=3">
    @endpush
@endif

@section('content')
    @php
        $fetchmailForm = $table === 'fetchmail';
        $fieldGroups = ['general' => $fields];
        if ($table === 'forwarding' && $canEdit) {
            $delivery = array_filter(array_intersect_key($fields, ['goto_mailbox' => true, 'active' => true]),
                static fn (array $field): bool => $field['editable'] && $field['display_in_form']);
            $fieldGroups = ['general' => array_diff_key($fields, $delivery), 'delivery' => $delivery];
        }
        if ($fetchmailForm) {
            $connectionOrder = array_fill_keys(['src_server', 'protocol', 'usessl', 'src_port', 'sslcertck', 'sslcertpath', 'sslfingerprint'], null);
            $connectionFields = array_replace(array_intersect_key($connectionOrder, $fields), array_intersect_key($fields, $connectionOrder));
            $mailboxField = array_intersect_key($fields, ['mailbox' => true]);
            $fieldGroups = [
                'mailbox' => $mailboxField,
                'connection' => array_filter($connectionFields, static fn (array $field): bool => (bool) $field['display_in_form']),
                'general' => array_diff_key($fields, $mailboxField, $connectionFields),
            ];
        }
        $compactCreateForm = ! $fetchmailForm && request()->routeIs('postfixadmin.admin.edit')
            && request()->input('edit', '') === ''
            && $table !== 'adminpassword'
            && ($table === 'aliasdomain' || \App\Support\Pfa\Config::bool('modern_ui'));
    @endphp

    <form id="edit_form" class="card" method="post" action="{{ $actionUrl }}">
        @csrf
        <h1 class="card-header h4 mb-0">{{ html_entity_decode($heading) }}</h1>
        <div class="card-body">
            @if ($errors)
                <ul class="alert alert-danger" role="alert">
                    @foreach ($errors as $error)
                        <li>{{ html_entity_decode((string) $error) }}</li>
                    @endforeach
                </ul>
            @endif
            @foreach ($fieldGroups as $group => $groupFields)
                @continue($groupFields === [])
                @if ($group === 'delivery')
                    <div class="d-flex flex-wrap align-items-center gap-2 gap-sm-4 mb-2" data-forwarding-options>
                        @foreach ($groupFields as $key => $field)
                            <div class="form-check mb-0 small">
                                <input type="hidden" name="value[{{ $key }}]" value="0">
                                <input class="form-check-input" type="checkbox" id="field-{{ $key }}" name="value[{{ $key }}]" value="1"
                                       @checked(in_array($values[$key] ?? $field['default'], [1, '1', true, 't'], true))
                                       @if ($field['desc'] !== '') aria-describedby="field-{{ $key }}-help" @endif>
                                <label class="form-check-label" for="field-{{ $key }}">{{ html_entity_decode($field['label']) }}</label>
                            </div>
                        @endforeach
                    </div>
                    @foreach ($groupFields as $key => $field)
                        @if ($field['desc'] !== '')
                            <div id="field-{{ $key }}-help" @class(['form-text', 'alert alert-warning py-2 mt-2 mb-0' => ! empty($field['warning'])])>{{ html_entity_decode($field['desc']) }}</div>
                        @endif
                    @endforeach
                    @continue
                @endif
                @if ($group === 'connection')
                    <fieldset class="mb-3" data-fetchmail-connection data-oauth-hosts="{{ implode(',', \App\Support\Pfa\Fetchmail::oauthHosts()) }}">
                        <legend class="h6 mb-2">{{ $labels['pFetchmail_connection'] ?? 'Connection' }}</legend>
                        <div class="row g-2">
                @elseif ($fetchmailForm)
                    <div class="row g-2 mb-3">
                @endif
            @foreach ($groupFields as $key => $field)
                @continue(!$field['display_in_form'])
                @php($value = $values[$key] ?? $field['default'])
                @if ($fetchmailForm && $key === 'src_password')
                    <div class="col-12 small text-body-secondary" data-oauth-hint hidden>{{ $labels['pFetchmail_oauth_hint'] }}</div>
                @endif
                <div @if ($fetchmailForm && $key === 'src_password') data-password-field @endif @class(['domain-create-only-field' => ($canSwitchToDomainAlias ?? false) && $key !== 'domain',
                    'mb-3' => ! $compactCreateForm && ! $fetchmailForm,
                    'row gx-0 gx-md-3 gy-1 mb-2' => $compactCreateForm,
                    'col-12' => $fetchmailForm,
                    'col-sm-6 col-md-4' => $fetchmailForm && ! in_array($key, ['mailbox', 'src_server'], true),])>
                    <label @class([
                        'form-label d-block' => ! $compactCreateForm,
                        'mb-1' => $fetchmailForm,
                        'form-label col-md-4 col-lg-3 mb-0 pt-md-1' => $compactCreateForm,
                    ]) @if ($key === 'alias_domain' && ($allowNewDomainAliasSource ?? false) && $canEdit && $field['editable']) id="domain-alias-source-label" @else for="field-{{ $key }}" @endif>{{ html_entity_decode($field['label']) }}</label>
                    <div @class([
                        'col-md-6 col-sm-8' => ! $compactCreateForm && ! $fetchmailForm,
                        'col-md-8 col-lg-7 col-xl-6' => $compactCreateForm,
                    ])>
                        @if ($field['type'] === 'totp')
                            @if ($value && $canReset)
                                <details id="field-{{ $key }}">
                                    <summary class="btn btn-sm btn-outline-danger">{{ $labels['pTOTP_reset'] ?? $labels['reset'] ?? 'Reset MFA' }}</summary>
                                    <button type="submit" name="reset_totp" value="1" class="btn btn-danger mt-2" formnovalidate>{{ $labels['pTOTP_reset'] ?? $labels['reset'] ?? 'Reset MFA' }}</button>
                                </details>
                            @else
                                <p>{{ $labels[$value ? 'YES' : 'NO'] }}</p>
                            @endif
                        @elseif (!$canEdit || !$field['editable'])
                            @unless(in_array($field['type'], ['pass', 'b64p'], true))
                                <p id="field-{{ $key }}" class="form-control-plaintext">
                                    {{ $field['type'] === 'enma' ? ($field['options'][$value] ?? '') : (is_array($value) ? implode(', ', $value) : $value) }}
                                </p>
                            @endunless
                        @elseif ($field['type'] === 'bool')
                            <input type="hidden" name="value[{{ $key }}]" value="0">
                            <input type="checkbox" id="field-{{ $key }}" name="value[{{ $key }}]" value="1" class="form-check-input"
                                   @if (! empty($field['warning'])) aria-describedby="field-{{ $key }}-help" @endif
                                   @checked(in_array($value, [1, '1', true, 't'], true))>
                        @elseif ($key === 'alias_domain' && ($allowNewDomainAliasSource ?? false))
                            <input type="checkbox" id="create-domain-alias-source" name="create_domain_alias_source"
                                   class="form-check-input" value="1" @checked($createDomainAliasSource)>
                            <label class="form-check-label ms-1" for="create-domain-alias-source">{{ $labels['domain_alias_create_source'] }}</label>
                            <div class="domain-alias-existing-source mt-2">
                                <select id="field-{{ $key }}" name="value[{{ $key }}]" class="form-select"
                                        aria-labelledby="domain-alias-source-label">
                                    <option value="">{{ $labels['domain_alias_select_source'] }}</option>
                                    @foreach ($field['options'] as $option)
                                        <option value="{{ $option }}" @selected((string) $option === (string) $value)>{{ html_entity_decode((string) $option) }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="domain-alias-new-source mt-2">
                                <input type="text" name="new_domain_alias_source" class="form-control" maxlength="253"
                                       value="{{ $newDomainAliasSource }}" autocapitalize="none" spellcheck="false"
                                       aria-labelledby="domain-alias-source-label" aria-describedby="domain-alias-origin-help">
                                <div class="form-text" id="domain-alias-origin-help">{{ $labels['domain_alias_source_help'] }}</div>
                            </div>
                        @elseif (in_array($field['type'], ['enum', 'enma'], true))
                            <select id="field-{{ $key }}" name="value[{{ $key }}]" class="form-select">
                                @foreach ($field['options'] as $optionKey => $option)
                                    @php($optionValue = $field['type'] === 'enma' ? $optionKey : $option)
                                    <option value="{{ $optionValue }}" @selected((string) $optionValue === (string) $value)>{{ html_entity_decode((string) $option) }}</option>
                                @endforeach
                            </select>
                        @elseif ($field['type'] === 'list')
                            <fieldset id="field-{{ $key }}">
                                <input type="hidden" name="value[{{ $key }}][]" value="">
                                @foreach ($field['options'] as $option)
                                    <label class="d-block">
                                        <input type="checkbox" name="value[{{ $key }}][]" value="{{ $option }}"
                                               @checked(in_array($option, (array) $value, true))>
                                        {{ $option }}
                                    </label>
                                @endforeach
                            </fieldset>
                        @elseif (in_array($field['type'], ['pass', 'b64p'], true))
                            <input type="password" class="form-control" id="field-{{ $key }}" name="value[{{ $key }}]"
                                   autocomplete="{{ in_array($key, ['oldpass', 'password_current'], true) ? 'current-password' : 'new-password' }}">
                        @elseif (in_array($field['type'], ['txtl', 'txta'], true))
                            <textarea class="form-control" id="field-{{ $key }}" name="value[{{ $key }}]" rows="8">{{ is_array($value) ? implode("\n", $value) : $value }}</textarea>
                        @else
                            <input type="text" class="form-control" id="field-{{ $key }}" name="value[{{ $key }}]"
                                   @if ($fetchmailForm && $key === 'src_folder' && $field['type'] === 'text')
                                       placeholder="{{ $labels['pFetchmail_folder_example'] }}" aria-describedby="fetchmail-folder-help"
                                   @endif
                                   @if ($group === 'connection' && $key === 'src_port' && $field['type'] === 'num')
                                       inputmode="numeric" aria-describedby="fetchmail-port-help"
                                   @endif
                                   value="{{ is_array($value) ? '' : $value }}">
                        @endif
                        @if ($fetchmailForm && $key === 'src_folder' && $field['type'] === 'text')
                            <div class="form-text" id="fetchmail-folder-help">{{ $labels['pFetchmail_folder_help'] }}</div>
                        @endif
                        @if ($group === 'connection' && $key === 'src_port')
                            <div class="form-text" id="fetchmail-port-help">{!! nl2br(e(html_entity_decode($field['desc'])), false) !!}<span data-fetchmail-default-port></span></div>
                        @elseif ($field['desc'] !== '' && (! $fetchmailForm || $key !== 'src_folder' || $field['desc'] !== ($labels['pFetchmail_desc_src_folder'] ?? '')))
                            <div id="field-{{ $key }}-help" @class(['form-text', 'alert alert-warning py-2 mt-2 mb-0' => ! empty($field['warning'])])>{!! nl2br(e(html_entity_decode($field['desc'])), false) !!}</div>
                        @endif
                    </div>
                </div>
                @if ($key === 'domain' && ($canSwitchToDomainAlias ?? false))
                    <div @class(['row gx-0 gx-md-3 gy-1 mb-2' => $compactCreateForm, 'mb-3' => ! $compactCreateForm])>
                        <label for="switch-to-domain-alias" @class([
                            'form-label d-block' => ! $compactCreateForm,
                            'form-label col-md-4 col-lg-3 mb-0 pt-md-1' => $compactCreateForm,
                        ])>{{ $labels['domain_alias_create_instead'] }}</label>
                        <div @class(['col-md-8 col-lg-7 col-xl-6' => $compactCreateForm, 'col-md-6 col-sm-8' => ! $compactCreateForm])>
                            <input type="checkbox" id="switch-to-domain-alias" name="switch_to_domain_alias" value="1" class="form-check-input">
                        </div>
                    </div>
                @endif
            @endforeach
                @if ($fetchmailForm)</div>@endif
                @if ($group === 'connection')</fieldset>@endif
            @endforeach
        </div>
        <div class="card-footer d-flex justify-content-end">
            <div class="btn-group">
                @if ($canEdit)
                    <button type="submit" class="btn btn-primary">
                        <i class="ti ti-pencil" aria-hidden="true"></i>
                        <span class="domain-create-submit">{{ $submit }}</span>
                        @if ($canSwitchToDomainAlias ?? false)
                            <span class="domain-alias-continue">{{ $labels['domain_alias_continue'] }}</span>
                        @endif
                    </button>
                @endif
                <a class="btn btn-secondary" href="{{ $backUrl }}">{{ $labels['cancel'] }}</a>
            </div>
        </div>
    </form>
    @if ($fetchmailForm && $fieldGroups['connection'] !== [])
    <script defer src="{{ asset('js/fetchmail.js') }}"></script>
    @endif
    @if ($table === 'alias' && !empty($fields['goto_default']['options']['stored']))
        <form method="post" action="{{ route('postfixadmin.admin.preference.delete') }}" class="mt-3" data-delete-confirm="{{ $labels['alias_goto_default_delete_confirm'] }}">
            @csrf
            <input type="hidden" name="domain" value="{{ $values['domain'] ?? '' }}">
            <p class="form-text mb-2">{{ $labels['alias_goto_default_current'] }}: {{ $fields['goto_default']['options']['stored'] }}</p>
            <button type="submit" class="btn btn-outline-danger" title="{{ $labels['alias_goto_default_delete'] }}"
                    aria-label="{{ $labels['alias_goto_default_delete'] }}">
                <i class="ti ti-x" aria-hidden="true"></i>
            </button>
        </form>
    @endif
@endsection
