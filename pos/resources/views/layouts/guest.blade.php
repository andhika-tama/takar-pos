@props(['title'])

<!doctype html>
<html lang="id">
<head>
    @include('partials.head')
</head>
<body class="bg-canvas font-sans text-body text-fg antialiased">
    <main {{ $attributes->class('mx-auto flex min-h-dvh max-w-100 flex-col px-6 pb-[calc(24px+var(--safe-bottom))]') }}>
        {{ $slot }}
    </main>
</body>
</html>
