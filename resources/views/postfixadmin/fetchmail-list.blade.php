@php
    $fetchmailValidation = \App\Support\Pfa\Fetchmail::validationEnabled();
    $detailFields = array_diff_key($fields, array_flip([
        'mailbox', 'src_user', 'src_server', 'protocol', 'usessl', 'active', 'date', 'src_password',
    ]));
@endphp
<div class="table-responsive">
    <table id="admin_table" class="table table-hover table-sm align-middle mb-0">
        <thead>
            <tr>
                <th scope="col">{{ $fields['mailbox']['label'] ?? $labels['pFetchmail_field_mailbox'] }}</th>
                <th scope="col">{{ $labels['pFetchmail_remote_account'] }}</th>
                <th scope="col">{{ $labels['pFetchmail_status'] }}</th>
                <th scope="col">{{ $labels['pFetchmail_last_attempt'] }}</th>
                <th scope="col">{{ $labels['pFetchmail_actions'] }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                @php
                    $id = $row[$idField] ?? null;
                    $enabled = in_array($row['active'] ?? null, [1, '1', true, 't'], true);
                    $date = $row['date'] ?? '';
                    $validationState = (string) ($row['validation_state'] ?? '');
                    $validated = str_starts_with($validationState, 'ok:');
                @endphp
                <tr>
                    <th scope="row" class="text-break">{{ isset($fields['mailbox']) ? ($row['mailbox'] ?? '') : '' }}</th>
                    <td>
                        @if (isset($fields['src_user']) && ($row['src_user'] ?? '') !== '')
                            <div class="text-break">{{ $row['src_user'] }}</div>
                        @endif
                        <small class="d-flex flex-wrap gap-1 column-gap-2 text-body-secondary">
                            @if (isset($fields['src_server']) && ($row['src_server'] ?? '') !== '')
                                <span class="text-break">{{ $row['src_server'] }}</span>
                            @endif
                            <span class="text-nowrap">
                                {{ isset($fields['protocol']) ? ($row['protocol'] ?? '') : '' }}
                                @if (isset($fields['usessl']) && in_array($row['usessl'] ?? null, [1, '1', true, 't'], true))
                                    SSL
                                @endif
                            </span>
                        </small>
                    </td>
                    <td>
                        @if ($fetchmailValidation && ! $validated)
                            <span class="small text-body-secondary">
                                {{ $labels[\App\Support\Pfa\FetchmailTransport::validationLabel($validationState)] }}
                            </span>
                        @endif
                        @if (isset($fields['active']) && (! $fetchmailValidation || $validated))
                            @if ($fetchmailValidation && $validated && !empty($row['_can_edit']) && $id !== null)
                                @include('postfixadmin.active-status', [
                                    'field' => 'active', 'status' => $row['active'], 'caption' => $labels['active'],
                                    'actionLabel' => $labels[$enabled ? 'pFetchmail_deactivate' : 'pFetchmail_activate'],
                                ])
                            @else
                                @include('postfixadmin.status-icon', ['statusKey' => 'active', 'status' => $row['active'] ?? false, 'statusCaption' => $labels['active']])
                            @endif
                        @endif
                    </td>
                    <td class="text-nowrap">
                        @if (isset($fields['date']))
                            {{ in_array($date, ['', '2000-01-01', '2000-01-01 00:00:00'], true) ? '—' : $date }}
                        @endif
                    </td>
                    <td>
                        <div class="d-flex flex-wrap align-items-center gap-1">
                            @if (!empty($row['_can_edit']) && $id !== null)
                                <a class="btn btn-sm btn-outline-secondary list-action-icon" title="{{ $labels['edit'] }}" aria-label="{{ $labels['edit'] }}"
                                   href="{{ route((request()->routeIs('postfixadmin.mailbox.*') ? 'postfixadmin.mailbox.' : 'postfixadmin.admin.') . 'edit', ['table' => $table, 'edit' => $id]) }}">
                                    <i class="ti ti-pencil" aria-hidden="true"></i>
                                </a>
                            @endif
                            @if ($fetchmailValidation && !empty($row['_can_edit']) && $id !== null)
                                <form method="post" action="{{ route((request()->routeIs('postfixadmin.mailbox.*') ? 'postfixadmin.mailbox.' : 'postfixadmin.admin.') . 'fetchmail.validate') }}">
                                    @csrf
                                    <input type="hidden" name="id" value="{{ $id }}">
                                    <button type="submit" class="btn btn-sm btn-outline-secondary">{{ $labels['pFetchmail_validate_connection'] }}</button>
                                </form>
                            @endif
                            <button type="button" class="btn btn-sm btn-outline-secondary text-nowrap"
                                    data-bs-toggle="collapse" data-bs-target="#fetchmail-detail-{{ $loop->index }}"
                                    aria-expanded="false" aria-controls="fetchmail-detail-{{ $loop->index }}">
                                {{ $labels['pFetchmail_details'] }}
                            </button>
                            @if (!empty($row['_can_delete']) && $id !== null)
                                @php
                                    $deletePrompt = sprintf($labels['confirm_delete_fetchmail'], $row['mailbox'] ?? $id);
                                    if (isset($fields['src_user']) && ($row['src_user'] ?? '') !== '') {
                                        $deletePrompt .= "\n".$labels['pFetchmail_remote_account'].': '.$row['src_user'];
                                    }
                                    if (isset($fields['src_server']) && ($row['src_server'] ?? '') !== '') {
                                        $deletePrompt .= "\n".$labels['pFetchmail_field_src_server'].': '.$row['src_server'];
                                    }
                                @endphp
                                <form method="post" action="{{ route((request()->routeIs('postfixadmin.mailbox.*') ? 'postfixadmin.mailbox.' : 'postfixadmin.admin.') . 'delete') }}"
                                      data-delete-confirm="{{ $deletePrompt }}">
                                    @csrf
                                    <input type="hidden" name="table" value="{{ $table }}">
                                    <input type="hidden" name="delete" value="{{ $id }}">
                                    <button type="submit" class="btn btn-sm btn-outline-danger list-action-icon"
                                            title="{{ $labels['del'] }}" aria-label="{{ $labels['del'] }}">
                                        <i class="ti ti-trash" aria-hidden="true"></i>
                                    </button>
                                </form>
                            @endif
                        </div>
                    </td>
                </tr>
                <tr class="collapse" id="fetchmail-detail-{{ $loop->index }}" style="transition: none">
                    <td colspan="5" class="p-0">
                        <div class="p-3 bg-body-tertiary">
                                <dl class="row g-2 g-md-3 mb-3 small">
                                    @if ($fetchmailValidation && ! $validated)
                                        @php
                                            $exitCode = \App\Support\Pfa\FetchmailTransport::validationExitCode($validationState);
                                            $validationLabel = \App\Support\Pfa\FetchmailTransport::validationLabel($validationState);
                                        @endphp
                                        <div class="col-12">
                                            <dt>{{ $labels['pFetchmail_validation_diagnostic'] }}</dt>
                                            <dd class="mb-0">
                                                {{ $labels[\App\Support\Pfa\FetchmailTransport::validationLabel($validationState)] }}
                                                @if ($exitCode !== null)
                                                    <span class="text-body-secondary">({{ $labels['pFetchmail_validation_exit_code'] }}: {{ $exitCode }})</span>
                                                @endif
                                                @isset($labels[$validationLabel.'_help'])
                                                    <p class="mb-0 mt-1">{{ $labels[$validationLabel.'_help'] }}</p>
                                                @endisset
                                            </dd>
                                        </div>
                                    @endif
                                    @foreach ($detailFields as $key => $field)
                                        @continue(in_array($field['type'], ['pass', 'b64p'], true))
                                        @php($value = $field['type'] === 'bool' ? ($row['_'.$key] ?? '') : ($row[$key] ?? ''))
                                        @continue($value === '' || $value === [] || ($key === 'src_port' && (int) $value === 0))
                                        <div @class(['col-12', 'order-last' => $key === 'returned_text', 'col-sm-6 col-lg-4' => $key !== 'returned_text'])>
                                        <dt>{{ html_entity_decode($field['label']) }}</dt>
                                        <dd class="text-break mb-0">
                                            @if ($key === 'returned_text')
                                                <pre class="text-break mb-1" style="white-space: pre-wrap; max-height: 12rem; overflow: auto">{{ $value }}</pre>
                                            @elseif (is_array($value))
                                                @foreach ($value as $entry)<div>{{ $entry }}</div>@endforeach
                                            @elseif ($field['type'] === 'bool')
                                                @include('postfixadmin.status-icon', ['statusKey' => $key, 'status' => $row[$key] ?? false, 'statusCaption' => $field['label']])
                                            @else
                                                {{ $value }}
                                            @endif
                                        </dd>
                                        </div>
                                    @endforeach
                                </dl>
                        </div>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
