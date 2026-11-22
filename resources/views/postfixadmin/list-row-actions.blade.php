<td class="list-col-action">
    @if (!empty($row['_can_edit']))
        <a class="btn btn-sm btn-primary list-action-icon"
           href="{{ route('postfixadmin.admin.edit', ['table' => $table, 'edit' => $id]) }}"
           title="{{ $labels['edit'] }}" aria-label="{{ $labels['edit'] }}">
            <i class="bi bi-pencil" aria-hidden="true"></i>
        </a>
    @endif
</td>
<td class="list-col-action">
    @if (!empty($row['_can_delete']))
        @include('postfixadmin.delete-item')
    @endif
</td>
