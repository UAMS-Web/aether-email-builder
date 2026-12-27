{{-- The public signup pages' shared layout, in the sending site's brand: its lockup and name, its parent entity's lockup, and its postal address. --}}
<!DOCTYPE html>
<html lang="{{ $lang }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>{{ $title ?? 'Email subscriptions' }} | {{ $brand->siteName }}</title>
<style>
body { margin: 0; background: #f3f4f6; color: #1f2937; font-family: Arial, Helvetica, sans-serif; font-size: 16px; line-height: 1.5; }
.aeb-page { max-width: 640px; margin: 0 auto; padding: 24px 16px; }
.aeb-panel { background: #ffffff; border-radius: 4px; padding: 24px; }
.aeb-brand { margin-bottom: 24px; }
.aeb-brand img { display: block; max-width: 200px; height: auto; }
.aeb-site-name { margin: 8px 0 0; font-weight: 700; }
.aeb-parent { margin: 4px 0 0; }
.aeb-parent img { max-width: 160px; }
h1 { font-size: 28px; line-height: 1.25; margin: 0 0 16px; }
a { color: #1d4ed8; text-underline-offset: 2px; }
button { background: #1d4ed8; color: #ffffff; border: 0; border-radius: 4px; padding: 12px 20px; font: inherit; font-weight: 700; cursor: pointer; }
button:focus-visible, a:focus-visible, input:focus-visible { outline: 3px solid #1f2937; outline-offset: 2px; }
fieldset { border: 0; margin: 0 0 16px; padding: 0; }
legend { font-weight: 700; margin-bottom: 8px; }
.aeb-choice { display: block; margin: 8px 0; }
.aeb-notice { border-left: 4px solid #15803d; padding: 8px 12px; background: #f0fdf4; }
.aeb-notice p { margin: 0; }
.aeb-notice p + p { margin-top: 8px; }
.aeb-footer { margin-top: 24px; font-size: 14px; color: #4b5563; }
</style>
</head>
<body>
<div class="aeb-page">
<header class="aeb-brand">
@if ($brand->logoUrl)<img src="{{ $brand->logoUrl }}" alt="{{ $brand->logoAltBesideName() }}">@endif
<p class="aeb-site-name">{{ $brand->siteName }}</p>
@if ($brand->parentName)<p class="aeb-parent">@if ($brand->parentLogoUrl)<img src="{{ $brand->parentLogoUrl }}" alt="{{ $brand->parentName }}">@else{{ $brand->parentName }}@endif</p>@endif
</header>
<main class="aeb-panel">
@yield('content')
</main>
@if ($brand->hasPostalAddress())
<footer class="aeb-footer"><address>{!! implode('<br>', array_map('e', $brand->postalAddress)) !!}</address></footer>
@endif
</div>
</body>
</html>
