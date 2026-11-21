{{-- Derived from Postfix Admin templates/editform.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <div id="edit_form" class="card card-body">
        <h1 class="h4">{{ html_entity_decode($heading) }}</h1>
        @if ($errors)
            <ul class="alert alert-danger" role="alert">
                @foreach ($errors as $error)
                    <li>{{ html_entity_decode((string) $error) }}</li>
                @endforeach
            </ul>
        @endif
        <form method="post" action="{{ $actionUrl }}">
            @csrf
            @foreach ($fields as $key => $field)
                @continue(!$field['display_in_form'])
                @php($value = $values[$key] ?? $field['default'])
                <div class="mb-3">
                    <label for="field-{{ $key }}">{{ html_entity_decode($field['label']) }}</label>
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
                        <textarea class="form-control" id="field-{{ $key }}" name="value[{{ $key }}]" rows="8">{{ is_array($value) ? implode("
", $value) : $value }}</textarea>
                    @else
                        <input type="text" class="form-control" id="field-{{ $key }}" name="value[{{ $key }}]" value="{{ is_array($value) ? '' : $value }}">
                    @endif
                    @if ($field['desc'] !== '')
                        <div class="form-text">{{ html_entity_decode($field['desc']) }}</div>
                    @endif
                </div>
            @endforeach
            <a class="btn btn-secondary" href="{{ $backUrl }}">{{ $labels['cancel'] }}</a>
            @if ($canEdit)
                <button type="submit" class="btn btn-primary">{{ $submit }}</button>
            @endif
        </form>
        @if ($table === 'alias' && !empty($fields['goto_default']['options']['stored']))
            <form method="post" action="{{ route('postfixadmin.admin.preference.delete') }}" class="mt-3">
                @csrf
                <input type="hidden" name="domain" value="{{ $values['domain'] ?? '' }}">
                <button type="submit" class="btn btn-outline-danger">{{ $labels['alias_goto_default_delete'] }}</button>
            </form>
        @endif
    </div>
@endsection
