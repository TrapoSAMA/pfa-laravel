@if (count($pagination) > 4)
    <nav aria-label="{{ $heading }}">
        <ul @class(['pagination flex-wrap', 'mb-0' => $compact ?? false])>
            @foreach ($pagination as $item)
                <li class="page-item @if (!empty($item['active'])) active @endif">
                    @if (!empty($item['disabled']) || !empty($item['active']))
                        <span class="page-link" @if (!empty($item['active'])) aria-current="page" @endif>{{ html_entity_decode($item['label']) }}</span>
                    @else
                        <a class="page-link" href="{{ html_entity_decode($item['url']) }}">{{ html_entity_decode($item['label']) }}</a>
                    @endif
                </li>
            @endforeach
        </ul>
    </nav>
@endif
