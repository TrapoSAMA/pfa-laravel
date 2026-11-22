    @if ($showStatus && \App\Support\Pfa\Config::bool('show_status_key'))
        @php
            $legend = [];
            $showDestinations = \App\Support\Pfa\Config::bool('show_undeliverable');
            foreach (['undeliverable', 'external', 'popimap'] as $kind) {
                if ($kind === 'popimap' ? \App\Support\Pfa\Config::bool('show_popimap') : $showDestinations) {
                    $label = $labels['pStatus_'.$kind];
                    $legend[] = [
                        'present' => true,
                        'label' => $labels['pStatus_'.$kind.'_tooltip'] ?? $label,
                        'color' => \App\Support\Pfa\Config::read_string('show_'.$kind.'_color'),
                        'text' => $label,
                    ];
                }
            }
            $colors = \App\Support\Pfa\Config::read_array('show_custom_colors');
            foreach (\App\Support\Pfa\Config::read_array('show_custom_domains') as $index => $pattern) {
                $label = $labels['pStatus_custom'].$pattern;
                $legend[] = ['present' => true, 'label' => $label, 'color' => $colors[$index] ?? '', 'text' => $label];
            }
        @endphp
        <div class="mt-4 d-flex flex-wrap gap-2">
            @foreach ($legend as $indicator)
                <span>@include('postfixadmin.status-indicators', ['indicators' => [$indicator]]) = {{ $indicator['text'] }}</span>
            @endforeach
        </div>
    @endif
