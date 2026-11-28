{{-- Derived from Postfix Admin templates/editform.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    @php
        $compactCreateForm = request()->routeIs('postfixadmin.admin.edit')
            && request()->input('edit', '') === ''
            && $table !== 'adminpassword'
            && \App\Support\Pfa\Config::bool('modern_ui');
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
            @foreach ($fields as $key => $field)
                @continue(!$field['display_in_form'])
                @php($value = $values[$key] ?? $field['default'])
                <div @class(['mb-3' => ! $compactCreateForm, 'row gx-0 gx-md-3 gy-1 mb-2' => $compactCreateForm])>
                    <label @class([
                        'form-label d-block' => ! $compactCreateForm,
                        'form-label col-md-4 col-lg-3 mb-0 pt-md-1' => $compactCreateForm,
                    ]) for="field-{{ $key }}">{{ html_entity_decode($field['label']) }}</label>
                    <div @class([
                        'col-md-6 col-sm-8' => ! $compactCreateForm,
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
                                   @checked(in_array($value, [1, '1', true, 't'], true))>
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
                            <input type="text" class="form-control" id="field-{{ $key }}" name="value[{{ $key }}]" value="{{ is_array($value) ? '' : $value }}">
                        @endif
                        @if ($field['desc'] !== '')
                            <div class="form-text">{!! nl2br(e(html_entity_decode($field['desc'])), false) !!}</div>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
        <div class="card-footer d-flex justify-content-end">
            <div class="btn-group">
                @if ($canEdit)
                    <button type="submit" class="btn btn-primary"><i class="bi bi-pencil" aria-hidden="true"></i> {{ $submit }}</button>
                @endif
                <a class="btn btn-secondary" href="{{ $backUrl }}">{{ $labels['cancel'] }}</a>
            </div>
        </div>
    </form>
    @if ($table === 'alias' && !empty($fields['goto_default']['options']['stored']))
        <form method="post" action="{{ route('postfixadmin.admin.preference.delete') }}" class="mt-3">
            @csrf
            <input type="hidden" name="domain" value="{{ $values['domain'] ?? '' }}">
            <p class="form-text mb-2">{{ $labels['alias_goto_default_current'] }}: {{ $fields['goto_default']['options']['stored'] }}</p>
            <button type="submit" class="btn btn-outline-danger" title="{{ $labels['alias_goto_default_delete'] }}"
                    aria-label="{{ $labels['alias_goto_default_delete'] }}">
                <i class="bi bi-x-lg" aria-hidden="true"></i>
            </button>
        </form>
    @endif
@endsection
