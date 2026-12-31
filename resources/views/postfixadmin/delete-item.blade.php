@if ($table === 'mailbox')
<form class="d-inline-block" method="post" action="{{ route('postfixadmin.admin.delete') }}">
    @csrf
    <input type="hidden" name="table" value="mailbox">
    <input type="hidden" name="delete" value="{{ $id }}">
    <button type="submit" class="btn btn-sm btn-outline-danger list-action-icon" title="{{ $labels['del'] }}" aria-label="{{ $labels['del'] }}">
        <i class="ti ti-trash" aria-hidden="true"></i>
    </button>
</form>
@else
@php($deletePrompt = $labels['confirm_delete_'.$table] ?? null)
<details class="d-inline-block">
    <summary class="btn btn-sm {{ !empty($outline) ? 'btn-outline-danger' : 'btn-danger' }} list-action-icon" title="{{ $labels['del'] }}"
        data-delete-confirm="{{ $deletePrompt ? sprintf($deletePrompt, $id) : $labels['confirm'].' '.$id }}">
        <i class="ti ti-trash" aria-hidden="true"></i>
        <span class="visually-hidden">{{ $labels['del'] }}</span>
    </summary>
    <form method="post" action="{{ route('postfixadmin.admin.delete') }}" class="mt-2">
        @csrf
        <input type="hidden" name="table" value="{{ $table }}">
        <input type="hidden" name="delete" value="{{ $id }}">
        <p>{{ $id }}</p>
        <button type="submit" class="btn btn-sm btn-danger">{{ $labels['del'] }}</button>
    </form>
</details>
@endif
