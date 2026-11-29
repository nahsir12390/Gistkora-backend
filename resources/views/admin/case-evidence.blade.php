<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>GistKora case evidence</title>
    <style>
        :root { color-scheme: light dark; }
        body { font: 1rem/1.6 system-ui, sans-serif; margin: 2rem auto; padding: 0 1rem; max-width: 56rem; }
        .summary { white-space: pre-wrap; overflow-wrap: anywhere; }
    </style>
</head>
<body>
    <main>
        <h1>Retained case evidence</h1>
        <p class="summary">{{ $summary }}</p>
        @if ($links !== [])
            <h2>Reported post images</h2>
            <ol>
                @foreach ($links as $link)
                    <li><a href="{{ $link }}" rel="noreferrer">View image {{ $loop->iteration }}</a></li>
                @endforeach
            </ol>
        @endif
    </main>
</body>
</html>
