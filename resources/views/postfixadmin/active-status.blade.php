@php($enabled = in_array($status, [1, '1', true, 't'], true))
<form method="post" action="{{ route('postfixadmin.admin.active') }}">
    @csrf
    <input type="hidden" name="table" value="{{ $table }}">
    <input type="hidden" name="id" value="{{ $id }}">
    <input type="hidden" name="field" value="{{ $field }}">
    <input type="hidden" name="active" value="{{ $enabled ? 0 : 1 }}">
    <button class="btn btn-sm btn-outline-secondary" type="submit" aria-label="{{ $caption }} {{ $labels[$enabled ? 'YES' : 'NO'] }}">
        {{ $labels[$enabled ? 'YES' : 'NO'] }}
    </button>
</form>
