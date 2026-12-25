{{-- A campaign's preflight result, shown as a live preview target beside the entry, with the editor's unsaved changes. Every value is escaped. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Preflight') }}</title>
    <style>
        body { color: #1f2937; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; font-size: 15px; line-height: 1.5; margin: 0; padding: 24px; }
        h1 { font-size: 20px; margin: 0 0 8px 0; }
        code { font-size: 13px; }
    </style>
</head>
<body>
    <h1>{{ __('Preflight') }}</h1>
    @include('aether-email-builder::preview._findings', ['result' => $result, 'heading' => 'h2'])
</body>
</html>
