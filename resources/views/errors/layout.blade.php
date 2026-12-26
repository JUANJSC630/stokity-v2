{{-- Self-contained on purpose: no Vite, no CDN, no database. It has to render when the rest does not. --}}
@php $appearance = in_array(request()->cookie('appearance'), ['light', 'dark'], true) ? request()->cookie('appearance') : 'system'; @endphp
<!DOCTYPE html>
<html lang="es" @class(['dark' => $appearance === 'dark'])>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('title') - {{ config('app.name', 'Stokity') }}</title>
    @if ($appearance === 'system')
        <script>
            if (window.matchMedia('(prefers-color-scheme: dark)').matches) document.documentElement.classList.add('dark');
        </script>
    @endif
    <style>
        :root { --bg: #fff; --text: #18181b; --muted: #52525b; --line: #d4d4d8; --button: #18181b; --on-button: #fff; color-scheme: light; }
        .dark { --bg: #0a0a0a; --text: #fafafa; --muted: #a1a1aa; --line: #3f3f46; --button: #fafafa; --on-button: #18181b; color-scheme: dark; }
        * { box-sizing: border-box; margin: 0; }
        body { min-height: 100vh; display: grid; place-items: center; padding: 1.5rem; background: var(--bg); color: var(--text); font-family: 'Instrument Sans', ui-sans-serif, system-ui, -apple-system, 'Segoe UI', sans-serif; }
        main { width: 100%; max-width: 28rem; text-align: center; }
        .code { color: var(--muted); font-size: 0.875rem; font-weight: 600; letter-spacing: 0.05em; }
        h1 { margin-top: 0.5rem; font-size: 1.5rem; line-height: 1.25; }
        p { margin-top: 0.75rem; color: var(--muted); line-height: 1.5; }
        nav { margin-top: 1.75rem; display: flex; flex-wrap: wrap; gap: 0.75rem; justify-content: center; }
        a { display: inline-flex; align-items: center; min-height: 2.75rem; padding: 0 1.25rem; border: 1px solid var(--line); border-radius: 0.75rem; color: var(--text); font-size: 0.875rem; font-weight: 600; text-decoration: none; }
        a.primary { border-color: var(--button); background: var(--button); color: var(--on-button); }
        a:focus-visible { outline: 2px solid var(--text); outline-offset: 2px; }
    </style>
</head>
<body>
    <main>
        <div class="code">Error @yield('code')</div>
        <h1>@yield('title')</h1>
        <p>@yield('message')</p>
        {{-- _top: Inertia shows an error page inside a frame. --}}
        <nav>@yield('actions')</nav>
    </main>
</body>
</html>
