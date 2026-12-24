{{-- A campaign's preflight result, shown as a live preview target beside the entry. Every value is escaped. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Preflight</title>
    <style>
        body { color: #1f2937; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; font-size: 15px; line-height: 1.5; margin: 0; padding: 24px; }
        h1 { font-size: 20px; margin: 0 0 4px 0; }
        h2 { font-size: 16px; margin: 24px 0 8px 0; }
        .summary { margin: 0 0 16px 0; }
        ul { list-style: none; margin: 0; padding: 0; }
        li { border-left: 4px solid; border-radius: 4px; margin: 0 0 12px 0; padding: 8px 12px; }
        .blocker { background: #fef2f2; border-color: #b91c1c; }
        .warning { background: #fffbeb; border-color: #92400e; }
        .message { margin: 0; }
        .meta { color: #4b5563; font-size: 13px; margin: 4px 0 0 0; }
        code { font-size: 13px; }
    </style>
</head>
<body>
    <h1>Preflight</h1>
    @if ($result->passes())
        <p class="summary">Nothing blocks this campaign from being sent.@if ($result->warnings() !== []) Read the warnings below before sending.@endif</p>
    @else
        <p class="summary">This campaign cannot be sent until the {{ count($result->blockers()) === 1 ? 'blocker' : count($result->blockers()).' blockers' }} below {{ count($result->blockers()) === 1 ? 'is' : 'are' }} fixed.</p>
    @endif

    @foreach (['blockers' => $result->blockers(), 'warnings' => $result->warnings()] as $heading => $findings)
        @if ($findings !== [])
            <h2>{{ ucfirst($heading) }}</h2>
            <ul>
                @foreach ($findings as $finding)
                    <li class="{{ $finding->severity->value }}">
                        <p class="message">{{ $finding->message }}</p>
                        <p class="meta"><code>{{ $finding->rule }}</code>: {{ $finding->authority }}</p>
                    </li>
                @endforeach
            </ul>
        @endif
    @endforeach
</body>
</html>
