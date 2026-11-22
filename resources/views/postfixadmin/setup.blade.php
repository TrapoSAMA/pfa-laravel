@extends('postfixadmin.layout')

@section('content')
    <h1 class="h2">Configure and Setup Postfixadmin</h1>

    @if (!$setupPassword || $hash !== null || $hashError)
        <section class="mb-3">
            <h2 class="h2">Generate setup_password</h2>
            <p>Set the resulting hash as the setup password in <code>pfa-config/config.local.php</code>.</p>
            @if ($hash !== null)<pre class="text-break">{{ $hash }}</pre>@endif
            @if ($hashError)<p class="alert alert-danger" role="alert">{{ $hashError }}</p>@endif
            <form method="post" action="{{ route('postfixadmin.setup') }}">
                @csrf
                <div class="row mb-2">
                    <label for="new_setup_password" class="col-sm-4">Setup password</label>
                    <div class="col-sm-4">
                        <input id="new_setup_password" name="new_setup_password" class="form-control" type="password" autocomplete="new-password" minlength="5" maxlength="72" required>
                    </div>
                </div>
                <div class="row mb-2">
                    <label for="new_setup_password_confirmation" class="col-sm-4">Setup password (again)</label>
                    <div class="col-sm-4">
                        <input id="new_setup_password_confirmation" name="new_setup_password_confirmation" class="form-control" type="password" autocomplete="new-password" minlength="5" maxlength="72" required>
                    </div>
                </div>
                <button name="action" value="hash" class="btn btn-primary offset-sm-4" type="submit">Generate setup_password hash</button>
            </form>
        </section>
    @endif

    <section class="mb-3">
        <h2 class="h2">Hosting Environment Check</h2>
        <ul>
            <li>PHP {{ PHP_VERSION }}</li>
            @foreach (array_combine(['mbstring', 'openssl', 'pdo', 'simplexml', 'session'], $extensions) as $extension => $loaded)
                <li @class(['text-danger' => !$loaded])>{{ $extension }} {{ $loaded ? 'available' : 'unavailable' }}</li>
            @endforeach
        </ul>
        <h2 class="h2">Database</h2>
        <ul>
            <li @class(['text-danger' => !$connected])>{{ $connected ? 'Database connection available.' : 'Database unavailable. Check the Postfix Admin configuration.' }}</li>
            @if ($schema !== null)<li>Schema revision {{ $schema }}</li>@endif
        </ul>
    </section>

    @if ($setupPassword && $connected)
        <section class="card card-body mb-3">
            <h2 class="h5">Update database schema</h2>
            <form method="post" action="{{ route('postfixadmin.upgrade') }}">
                @csrf
                <label for="upgrade_password">Setup password</label>
                <input id="upgrade_password" name="setup_password" class="form-control mb-2" type="password" autocomplete="current-password" required>
                <button class="btn btn-primary" type="submit">Update schema</button>
            </form>
        </section>
        @if ($schema !== null)
            <section class="card card-body mb-3">
                <h2 class="h5">Database integrity</h2>
                <form method="post" action="{{ route('postfixadmin.setup') }}">
                    @csrf
                    <label for="integrity_password">Setup password</label>
                    <input id="integrity_password" name="setup_password" class="form-control mb-2" type="password" autocomplete="current-password" required>
                    <button class="btn btn-secondary" type="submit" name="action" value="integrity">Check integrity</button>
                </form>
                @if ($integrity !== null)
                    <ul class="mt-2">
                        @forelse (array_filter($integrity, fn ($item) => $item['orphan_count'] > 0) as $item)
                            <li>{{ $item['child_table'] }}.{{ $item['child_column'] }} → {{ $item['parent_table'] }} ({{ $item['orphan_count'] }})
                                @if ($item['sample_values'])<div>{{ implode(', ', $item['sample_values']) }}</div>@endif
                            </li>
                        @empty
                            <li>No orphaned records found.</li>
                        @endforelse
                    </ul>
                @endif
            </section>
            <section class="card card-body mb-3">
                <h2 class="h5">Add a global administrator</h2>
                @if ($created)<p class="alert alert-success">Administrator created.</p>@endif
                @foreach ($error ?? [] as $message)
                    <p class="alert alert-danger" role="alert">{{ $message }}</p>
                @endforeach
                <form method="post" action="{{ route('postfixadmin.setup') }}">
                    @csrf
                    @foreach (['setup_password' => 'Setup password', 'username' => 'Administrator', 'password' => 'Password', 'password2' => 'Confirm password'] as $field => $label)
                        <label for="create_{{ $field }}">{{ $label }}</label>
                        <input id="create_{{ $field }}" name="{{ $field }}" class="form-control mb-2"
                               type="{{ $field === 'username' ? 'text' : 'password' }}"
                               autocomplete="{{ match ($field) { 'username' => 'username', 'setup_password' => 'current-password', default => 'new-password' } }}" required>
                    @endforeach
                    <button class="btn btn-primary" type="submit" name="action" value="create-admin">Add administrator</button>
                </form>
            </section>
        @endif
    @endif
    <a href="{{ route('postfixadmin.admin.login') }}">Sign in to Postfix Admin</a>
@endsection
