<details class="d-inline-block">
    <summary class="btn btn-sm btn-outline-danger">{{ $labels['del'] }}</summary>
    <form method="post" action="{{ route('postfixadmin.admin.delete') }}" class="mt-2">
        @csrf
        <input type="hidden" name="table" value="{{ $table }}">
        <input type="hidden" name="delete" value="{{ $id }}">
        <p>{{ $id }}</p>
        <button type="submit" class="btn btn-sm btn-danger">{{ $labels['del'] }}</button>
    </form>
</details>
