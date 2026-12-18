@php($enabled = in_array($status, [1, '1', true, 't'], true))
<form method="post" action="{{ route((request()->routeIs('postfixadmin.mailbox.*') ? 'postfixadmin.mailbox.' : 'postfixadmin.admin.') . 'active') }}">
    @csrf
    <input type="hidden" name="table" value="{{ $table }}">
    <input type="hidden" name="id" value="{{ $id }}">
    <input type="hidden" name="field" value="{{ $field }}">
    <input type="hidden" name="active" value="{{ $enabled ? 0 : 1 }}">
    @php($statusLabel = $caption.': '.$labels[$enabled ? 'YES' : 'NO'])
    <button type="submit"
            class="btn btn-sm list-action-icon btn-{{ !empty($toggleStyle) ? 'outline-secondary' : ($enabled ? 'warning' : 'info') }}"
            aria-label="{{ $actionLabel ?? $statusLabel }}" title="{{ $statusLabel }}">
        <i class="ti {{ !empty($toggleStyle) ? 'ti-power' : ($enabled ? 'ti-check' : 'ti-x') }}" aria-hidden="true"></i>
    </button>
</form>
