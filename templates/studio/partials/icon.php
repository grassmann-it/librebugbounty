<?php

// SVG children from lucide-static 1.72.0. See public/icons/LICENSE-lucide.txt.
$icons = [
    'sun' => '<circle cx="12" cy="12" r="4"/>'
        .'<path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/>'
        .'<path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/>',
    'moon' => '<path d="M20.985 12.486a9 9 0 1 1-9.473-9.472c.405-.022.617.46.402.803a6 6 0 0 0 8.268 8.268c.344-.215.825-.004.803.401"/>',
    'intake' => '<path d="M12 15V3"/>'
        .'<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>'
        .'<path d="m7 10 5 5 5-5"/>',
    'download' => '<path d="M12 3v12m-5-5 5 5 5-5M4 20h16"/>',
    'inbox' => '<polyline points="22 12 16 12 14 15 10 15 8 12 2 12"/>'
        .'<path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/>',
    'mail' => '<rect width="20" height="16" x="2" y="4" rx="2"/>'
        .'<path d="m22 7-8.991 5.727a1.94 1.94 0 0 1-2.009 0L2 7"/>',
    'clipboard-list' => '<rect width="8" height="4" x="8" y="2" rx="1"/>'
        .'<path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2m2 8h6m-6 5h6M8 12h.01M8 17h.01"/>',
    'review' => '<rect width="18" height="18" x="3" y="3" rx="2"/>'
        .'<path d="m16 9-5.5 5.5L8 12"/>',
    'send' => '<path d="M14.536 21.686a.5.5 0 0 0 .937-.024l6.5-19a.496.496 0 0 0-.635-.635l-19 6.5a.5.5 0 0 0-.024.937l7.93 3.18a2 2 0 0 1 1.112 1.11z"/>'
        .'<path d="m21.854 2.147-10.94 10.939"/>',
    'activity' => '<path d="M22 12h-2.48a2 2 0 0 0-1.93 1.46l-2.35 8.36a.25.25 0 0 1-.48 0L9.24 2.18a.25.25 0 0 0-.48 0l-2.35 8.36A2 2 0 0 1 4.49 12H2"/>',
    'search' => '<path d="m21 21-4.34-4.34"/>'
        .'<circle cx="11" cy="11" r="8"/>',
    'settings' => '<path d="M10 5H3"/>'
        .'<path d="M12 19H3"/>'
        .'<path d="M14 3v4"/>'
        .'<path d="M16 17v4"/>'
        .'<path d="M21 12h-9"/>'
        .'<path d="M21 19h-5"/>'
        .'<path d="M21 5h-7"/>'
        .'<path d="M8 10v4"/>'
        .'<path d="M8 12H3"/>',
    'keyboard' => '<path d="M10 8h.01"/>'
        .'<path d="M12 12h.01"/>'
        .'<path d="M14 8h.01"/>'
        .'<path d="M16 12h.01"/>'
        .'<path d="M18 8h.01"/>'
        .'<path d="M6 8h.01"/>'
        .'<path d="M7 16h10"/>'
        .'<path d="M8 12h.01"/>'
        .'<rect width="20" height="16" x="2" y="4" rx="2"/>',
    'info' => '<circle cx="12" cy="12" r="10"/>'
        .'<path d="M12 16v-4"/>'
        .'<path d="M12 8h.01"/>',
    'chev-down' => '<path d="m6 9 6 6 6-6"/>',
    'external' => '<path d="M7 7h10v10"/>'
        .'<path d="M7 17 17 7"/>',
    'refresh' => '<path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/>'
        .'<path d="M21 3v5h-5"/>'
        .'<path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/>'
        .'<path d="M8 16H3v5"/>',
    'check-circle' => '<circle cx="12" cy="12" r="10"/>'
        .'<path d="m16 9-5.5 5.5L8 12"/>',
    'alert' => '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/>'
        .'<path d="M12 9v4"/>'
        .'<path d="M12 17h.01"/>',
    'plus' => '<path d="M5 12h14"/>'
        .'<path d="M12 5v14"/>',
    'x' => '<path d="M18 6 6 18"/>'
        .'<path d="m6 6 12 12"/>',
];

return static function (string $name) use ($icons): string {
    return '<svg class="lbb-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor"'
        .' stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        .$icons[$name].'</svg>';
};
