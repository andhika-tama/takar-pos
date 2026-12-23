<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#FFFDF9">
@if ($themed ?? false)
{{-- KasirGelap, the till only: before the stylesheet, so a dark till never flashes white. The colours are the surface token of each theme. --}}
<script>
    window.takarTheme = (dark) => {
        if (dark) document.documentElement.dataset.theme = 'dark';
        else delete document.documentElement.dataset.theme;
        document.querySelector('meta[name="theme-color"]').content = dark ? '#211d18' : '#FFFDF9';
    };
    try {
        if (localStorage.getItem('takar-theme') === 'dark') takarTheme(true);
    } catch {}
</script>
@endif
<link rel="manifest" href="/manifest.webmanifest">
<title>{{ $title }} · {{ config('app.name') }}</title>
<link rel="preload" href="/fonts/plus-jakarta-sans-latin-wght-normal.woff2" as="font" type="font/woff2" crossorigin>
@vite(['resources/css/app.css', 'resources/js/app.js'])
