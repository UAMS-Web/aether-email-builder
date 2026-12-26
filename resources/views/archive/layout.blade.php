{{-- The archive page's own layout, for a site that names none of its own in `archive.layout`. --}}
<!DOCTYPE html>
<html lang="{{ $archive_lang }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $title }}</title>
{!! $archive_head !!}
<style>
body { margin: 0; font-family: Arial, Helvetica, sans-serif; line-height: 1.5; }
.aeb-archive > h1 { max-width: 600px; margin: 24px auto 0; padding: 0 16px; font-size: 28px; line-height: 1.25; }
a:focus-visible { outline: 3px solid currentcolor; outline-offset: 2px; }
</style>
</head>
<body>
<main>
{!! $template_content !!}
</main>
</body>
</html>
