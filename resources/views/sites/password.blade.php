<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Kata sandi · {{ $projectName }}</title>
    <style>
        :root {
            color-scheme: light;
            --bg: #f6f8fe;
            --fg: #0d1733;
            --card: #ffffff;
            --muted: #3e4e6e;
            --line: #5c7194;
            --button: #155eef;
            --button-text: #ffffff;
            --error: #b42318;
            --focus: #155eef;
        }

        @media (prefers-color-scheme: dark) {
            :root:not([data-theme="light"]) {
                color-scheme: dark;
                --bg: #081020;
                --fg: #edf3ff;
                --card: #0e1930;
                --muted: #c5d4ef;
                --line: #8eabdb;
                --button: #155eef;
                --button-text: #ffffff;
                --error: #ffb4ab;
                --focus: #8eabdb;
            }
        }

        :root[data-theme="dark"] {
            color-scheme: dark;
            --bg: #081020;
            --fg: #edf3ff;
            --card: #0e1930;
            --muted: #c5d4ef;
            --line: #8eabdb;
            --button: #155eef;
            --button-text: #ffffff;
            --error: #ffb4ab;
            --focus: #8eabdb;
        }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            min-height: 100vh;
            background: var(--bg);
            color: var(--fg);
            font-family: "Plus Jakarta Sans", "Segoe UI", sans-serif;
            line-height: 1.5;
        }

        main {
            width: min(28rem, calc(100% - 2rem));
            margin: 0 auto;
            padding: 2.5rem 0 3rem;
        }

        p.mark {
            margin: 0 0 1.5rem;
            font-size: 0.95rem;
            font-weight: 700;
            color: var(--fg);
        }

        form {
            background: var(--card);
            border: 1px solid var(--line);
            border-radius: 0.8rem;
            padding: 1.5rem;
        }

        h1 {
            margin: 0;
            font-size: 1.75rem;
            line-height: 1.2;
            letter-spacing: -0.03em;
        }

        .lead {
            margin: 0.75rem 0 0;
            color: var(--muted);
        }

        label {
            display: block;
            margin-top: 1.25rem;
            font-size: 0.875rem;
            font-weight: 600;
        }

        input[type="password"] {
            display: block;
            width: 100%;
            min-height: 44px;
            margin-top: 0.4rem;
            padding: 0.55rem 0.75rem;
            border: 1px solid var(--line);
            border-radius: 0.55rem;
            background: var(--card);
            color: var(--fg);
            font: inherit;
        }

        button {
            display: block;
            width: 100%;
            min-height: 44px;
            margin-top: 1rem;
            border: 0;
            border-radius: 0.7rem;
            background: var(--button);
            color: var(--button-text);
            font: inherit;
            font-weight: 700;
            cursor: pointer;
        }

        button:hover { filter: brightness(0.92); }
        button:active { transform: translateY(1px); }

        input:focus-visible,
        button:focus-visible {
            outline: 2px solid var(--focus);
            outline-offset: 2px;
        }

        .error {
            margin: 1rem 0 0;
            color: var(--error);
            font-weight: 600;
        }

        @media (prefers-reduced-motion: reduce) {
            button:active { transform: none; }
        }
    </style>
</head>
<body>
    <main>
        <p class="mark">Luncur</p>
        <form method="post" action="{{ $action }}">
            @csrf
            <input type="hidden" name="ticket" value="{{ $ticket }}">
            <input type="hidden" name="next" value="{{ $next }}">
            <h1>Situs ini terkunci</h1>
            <p class="lead">{{ $projectName }} hanya terbuka bagi yang punya kata sandinya.</p>
            <label for="site-password">Kata sandi</label>
            <input id="site-password" name="password" type="password" autocomplete="current-password" required maxlength="72">
            @if ($error)
                <p class="error" role="alert">{{ $error }}</p>
            @endif
            <button type="submit">Buka situs</button>
        </form>
    </main>
    <script>
        (function () {
            var match = document.cookie.match(/(?:^|; )appearance=([^;]*)/);
            var theme = match ? decodeURIComponent(match[1]) : '';
            if (theme === 'dark' || theme === 'light') {
                document.documentElement.setAttribute('data-theme', theme);
            }
        })();
    </script>
</body>
</html>
