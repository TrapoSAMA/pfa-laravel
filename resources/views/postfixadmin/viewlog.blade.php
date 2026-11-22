{{-- Derived from Postfix Admin templates/viewlog.tpl, GPL-2.0-or-later. --}}
@extends('postfixadmin.layout')

@section('content')
    <div class="card">
        <h1 class="card-header h4 mb-0">
            {{ str_replace('%s', (string) $pageSize, $labels[$domain === '*' ? 'pViewlog_welcome_all' : 'pViewlog_welcome']) }}
            @if ($domain !== '*') {{ $domain }} @endif
        </h1>
        <div class="card-body">
        <form method="post" action="{{ route('postfixadmin.admin.log') }}" class="d-flex flex-wrap gap-2 align-items-center">
            @csrf
            <label for="fDomain">{{ $labels['domain'] }}</label>
            <select id="fDomain" name="fDomain" class="form-select w-auto">
                <option value="*" @selected($domain === '*')>{{ $labels['pViewlog_all_domains'] }}</option>
                @foreach ($domains as $option)
                    <option value="{{ $option }}" @selected($domain === $option)>{{ $option }}</option>
                @endforeach
            </select>
            <label for="page_size">{{ $labels['pViewlog_per_page'] }}</label>
            <select id="page_size" name="page_size" class="form-select w-auto">
                @foreach ($sizes as $size)
                    <option value="{{ $size }}" @selected($pageSize === $size)>{{ $size }}</option>
                @endforeach
            </select>
            <button class="btn btn-secondary" type="submit">{{ $labels['go'] }}</button>
        </form>

        @if ($rows !== [])
            <div class="table-responsive mt-3">
                <table id="log_table" class="table">
                    <thead>
                        <tr>
                            @foreach (['pViewlog_timestamp', 'admin', 'domain', 'pViewlog_action', 'pViewlog_data'] as $key)
                                <th scope="col">{{ $labels[$key] }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <td>{{ $postgres ? gmdate('D M j H:i:s Y T', (int) $row['timestamp']) : $row['timestamp'] }}</td>
                                <td>{{ $row['username'] }}</td>
                                <td>{{ $row['domain'] }}</td>
                                <td>{{ $labels['pViewlog_action_'.$row['action']] ?? $row['action'] }}</td>
                                <td class="text-break">
                                    @if (\Illuminate\Support\Str::length((string) $row['data']) <= 35)
                                        {{ $row['data'] }}
                                    @else
                                        <details>
                                            <summary>{{ \Illuminate\Support\Str::limit((string) $row['data'], 35) }}</summary>
                                            <div class="text-break">{{ $row['data'] }}</div>
                                        </details>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($lastPage > 1)
            <nav aria-label="{{ $labels['pViewlog_pagination'] }}">
                <ul class="pagination flex-wrap">
                    @foreach ($pages as $number)
                        <li class="page-item @if ($number === $page) active @endif">
                            @if ($number === null)
                                <span class="page-link">&hellip;</span>
                            @elseif ($number === $page)
                                <span class="page-link" aria-current="page">{{ $number }}</span>
                            @else
                                <a class="page-link" href="{{ route('postfixadmin.admin.log', ['fDomain' => $domain, 'page_size' => $pageSize, 'page' => $number]) }}">{{ $number }}</a>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </nav>
        @endif
        </div>
    </div>
@endsection
