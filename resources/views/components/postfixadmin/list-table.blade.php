@props(['id', 'tableClass', 'labelledBy' => null])

<div {{ $attributes->class('table-responsive') }} @if ($labelledBy !== null) tabindex="0" role="region" aria-labelledby="{{ $labelledBy }}" @endif>
    <table id="{{ $id }}" class="{{ $tableClass }}">
        <thead>
            <tr>{{ $heading }}</tr>
        </thead>
        <tbody>{{ $slot }}</tbody>
    </table>
</div>
