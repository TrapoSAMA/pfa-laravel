<td @class(['text-end text-nowrap' => !empty($groupActions), 'list-col-action' => empty($groupActions)])>
    @if (!empty($groupActions))
        <div class="d-inline-flex flex-nowrap align-items-start gap-1">
    @endif
    @if (!empty($row['_can_edit']))
        <a class="btn btn-sm {{ !empty($groupActions) ? 'btn-outline-secondary' : 'btn-primary' }} list-action-icon"
           href="{{ route('postfixadmin.admin.edit', ['table' => $table, 'edit' => $id]) }}"
           title="{{ $labels['edit'] }}" aria-label="{{ $labels['edit'] }}">
            <i class="bi bi-pencil" aria-hidden="true"></i>
        </a>
    @endif
    @if (!empty($groupActions))
            @if (!empty($row['_can_edit']))
                @include('postfixadmin.active-status', ['field' => 'active', 'status' => $row['active'], 'caption' => $labels['active'], 'useIcon' => true, 'toggleStyle' => true])
            @endif
    @else
        </td>
        <td class="list-col-action">
    @endif
    @if (!empty($row['_can_delete']))
        @include('postfixadmin.delete-item', ['outline' => !empty($groupActions)])
    @endif
    @if (!empty($groupActions))
        </div>
    @endif
</td>
