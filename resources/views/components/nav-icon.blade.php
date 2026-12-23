@props([
    'name' => 'file',
    'active' => false,
    'class' => 'h-5 w-5',   // size (and any extra classes)
    'plain' => false,       // true: inherit the colour of the parent (mobile bar)
])

@php
    $paths = [
        'home' => '<path d="M3 9.75 12 4.5l9 5.25v9.75a1.5 1.5 0 0 1-1.5 1.5h-3.75v-6h-6v6H4.5A1.5 1.5 0 0 1 3 19.5V9.75Z"/>',
        'cart' => '<path d="M2.25 3h1.5l2.25 9h11.25l2.25-6H6"/>',
        'chart' => '<path d="M4.5 19.5v-12m6 12v-9m6 9v-6"/>',
        'clipboard' => '<path d="M9 5.25h6M9 9.75h6M9 14.25h6M4.5 4.5h15v15h-15z"/>',
        'x' => '<path d="M6 6l12 12M18 6l-12 12"/>',
        'trend' => '<path d="M3 17l6-6 4 4 7-7"/>',
        'alert' => '<path d="M12 9v3m0 4h.01"/><path d="M10.29 3.86 1.82 18a1.5 1.5 0 0 0 1.3 2.25h17.76a1.5 1.5 0 0 0 1.3-2.25L13.71 3.86a1.5 1.5 0 0 0-2.42 0Z"/>',
        'file' => '<path d="M6 2.25h9l3 3v13.5A1.5 1.5 0 0 1 16.5 21h-9A1.5 1.5 0 0 1 6 19.5V2.25Z"/>',
        'database' => '<ellipse cx="12" cy="6" rx="7" ry="3"/><path d="M5 6v6c0 1.66 3.13 3 7 3s7-1.34 7-3V6"/>',
        'book' => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M20 22V2H6.5A2.5 2.5 0 0 0 4 4.5v15Z"/>',
        'activity' => '<path d="M22 12h-4l-3 9-6-18-3 9H2"/>',
        'list' => '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
        'layers' => '<path d="M12 2 2 7l10 5 10-5-10-5Zm0 20-10-5"/><path d="M22 12l-10 5-10-5"/>',
        'grid' => '<path d="M3 3h7v7H3zM14 3h7v7h-7zM14 14h7v7h-7zM3 14h7v7H3z"/>',
        'bag' => '<path d="M6 2h12l2 7H4l2-7Z"/><path d="M4 9v11a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9"/>',
        'users' => '<path d="M18 21a8 8 0 0 0-12 0"/><circle cx="12" cy="7" r="4"/>',
        'archive' => '<rect x="3" y="3" width="18" height="4"/><path d="M5 7v13h14V7"/><path d="M10 12h4"/>',
        'repeat' => '<path d="M17 1l4 4-4 4"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><path d="M7 23l-4-4 4-4"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/>',
        'trash' => '<path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="M6 6l1 14h10l1-14"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1 1 0 0 0 .2 1.1l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1 1 0 0 0-1.1-.2 1 1 0 0 0-.6.9V20a2 2 0 1 1-4 0v-.2a1 1 0 0 0-.6-.9 1 1 0 0 0-1.1.2l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1 1 0 0 0 .2-1.1 1 1 0 0 0-.9-.6H4a2 2 0 1 1 0-4h.2a1 1 0 0 0 .9-.6 1 1 0 0 0-.2-1.1l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1 1 0 0 0 1.1.2H9a1 1 0 0 0 .6-.9V4a2 2 0 1 1 4 0v.2a1 1 0 0 0 .6.9h.1a1 1 0 0 0 1.1-.2l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1 1 0 0 0-.2 1.1V9c0 .4.2.7.6.9H20a2 2 0 1 1 0 4h-.2a1 1 0 0 0-.9.6Z"/>',
        'key' => '<path d="M15.75 5.25a3 3 0 1 1 4.243 4.243L9.75 19.736 4.5 21l1.264-5.25L15.75 5.25Z"/>',
        'shields' => '<path d="M11.998 2l.118 .007l.059 .008l.061 .013l.111 .034a.993 .993 0 0 1 .217 .112l.104 .082l.255 .218a11 11 0 0 0 7.189 2.537l.342 -.01a1 1 0 0 1 1.005 .717a13 13 0 0 1 -9.208 16.25a1 1 0 0 1 -.502 0a13 13 0 0 1 -9.209 -16.25a1 1 0 0 1 1.005 -.717a11 11 0 0 0 7.531 -2.527l.263 -.225l.096 -.075a.993 .993 0 0 1 .217 -.112l.112 -.034a.97 .97 0 0 1 .119 -.021l.115 -.007zm3.71 7.293a1 1 0 0 0 -1.415 0l-3.293 3.292l-1.293 -1.292l-.094 -.083a1 1 0 0 0 -1.32 1.497l2 2l.094 .083a1 1 0 0 0 1.32 -.083l4 -4l.083 -.094a1 1 0 0 0 -.083 -1.32z" />',
        'terminal' => '<path d="M4 17l6-6-6-6"/><path d="M12 19h8"/>',
        'printer'  => '<path d="M6 9V2h12v7"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/>',
        'mail'     => '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-10 5L2 7"/>',
        'logout' => '<path d="M15.75 9V5.25A2.25 2.25 0 0 0 13.5 3h-7.5A2.25 2.25 0 0 0 3.75 5.25v13.5A2.25 2.25 0 0 0 6 21h7.5a2.25 2.25 0 0 0 2.25-2.25V15" /><path d="M18 12H9m0 0 3-3m-3 3 3 3" />',
        'ticket' => '<path d="M15 5v2m0 4v2m0 4v2M5 5a2 2 0 0 0-2 2v3a2 2 0 1 1 0 4v3a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-3a2 2 0 1 1 0-4V7a2 2 0 0 0-2-2H5Z"/>',
        'receipt' => '<path d="M6 2.25h12v19.5l-3-1.5-3 1.5-3-1.5-3 1.5V2.25Z"/><path d="M9 7.5h6M9 11.25h6M9 15h3.75"/>',
        'card' => '<rect x="2.25" y="5.25" width="19.5" height="13.5" rx="2"/><path d="M2.25 9.75h19.5M6 15h3"/>',
        'tag' => '<path d="M3 3h7.5l10.5 10.5-7.5 7.5L3 10.5V3Z"/><path d="M7.5 7.5h.01"/>',
        'search' => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
        'pot' => '<path d="M4 10h16v6a4 4 0 0 1-4 4H8a4 4 0 0 1-4-4v-6Z"/><path d="M2 10h20M9 6.5c0-1 .8-1.5.8-2.5M14 6.5c0-1 .8-1.5.8-2.5"/>',
        'gauge' => '<path d="M3.5 15.5a8.5 8.5 0 1 1 17 0"/><path d="m12 15.5 4-5"/><path d="M3.5 19h17"/>',
        'dots' => '<path d="M5.25 12h.01M12 12h.01M18.75 12h.01"/>',
        'route' => '<circle cx="6" cy="19" r="2"/><circle cx="18" cy="5" r="2"/><path d="M8 19h8.5a3.5 3.5 0 0 0 0-7h-9a3.5 3.5 0 0 1 0-7H16"/>',
        'sliders' => '<path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/>',
    ];

    $iconClass = $plain ? '' : ($active
        ? 'text-white scale-110'
        : 'text-gray-400 group-hover:text-gray-700');
@endphp

<svg xmlns="http://www.w3.org/2000/svg"
     {{ $attributes->merge(['class' => "shrink-0 transition-all duration-200 {$iconClass} {$class}"]) }}
     fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
    {!! $paths[$name] ?? '<circle cx="12" cy="12" r="6"/>' !!}
</svg>