{{--
    A campaign's preview page in the Control Panel: its preflight result, then the compiled email framed with no scripts or its plain-text part, at the width and color scheme chosen, with both parts to download.
    The choices are links, so the page needs no script and every control is reached and used from the keyboard.
    Statamic compiles a Blade page's markup as a Vue template, so everything drawn from the campaign sits inside v-pre, where Vue reads no expression; every value is also escaped.
--}}
@extends('statamic::layout')
@section('title', $title)

@section('content')
<div v-pre class="aeb-preview" style="max-width: 72rem; margin: 0 auto;">
    <p style="margin: 0 0 4px 0;"><a href="{{ $entry->editUrl() }}">&larr; {{ __('Back to the campaign') }}</a></p>
    <h1 style="font-size: 1.5rem; font-weight: 600; margin: 0 0 16px 0;">{{ $title }}</h1>
    <p style="margin: 0 0 24px 0;">{{ __('This is the campaign as last saved. Save it to see a change here.') }}</p>

    <section style="margin: 0 0 32px 0;">
        <h2 style="font-size: 1.125rem; font-weight: 600; margin: 0 0 8px 0;">{{ __('Preflight') }}</h2>
        @include('aether-email-builder::preview._findings', ['result' => $result, 'heading' => 'h3'])
    </section>

    @if ($compiled !== null)
        <section aria-labelledby="aeb-preview-email" style="margin: 0 0 32px 0;">
            <h2 id="aeb-preview-email" style="font-size: 1.125rem; font-weight: 600; margin: 0 0 8px 0;">{{ __('Email') }}</h2>
            <p style="margin: 0 0 12px 0;"><strong>{{ __('Subject') }}:</strong> {{ $compiled->subject }}</p>

            <nav class="aeb-preview-toolbar" aria-label="{{ __('Preview options') }}" style="display: flex; flex-wrap: wrap; gap: 8px 24px; align-items: center; margin: 0 0 12px 0;">
                @foreach ([
                    'view' => [__('Show'), ['email' => __('Email'), 'text' => __('Plain text')]],
                    'width' => [__('Width'), ['desktop' => __('Desktop'), 'mobile' => __('Mobile')]],
                    'scheme' => [__('Color scheme'), ['light' => __('Light'), 'dark' => __('Dark')]],
                ] as $name => [$label, $choices])
                    <div role="group" aria-labelledby="aeb-preview-{{ $name }}" style="display: flex; gap: 4px; align-items: center;">
                        <span id="aeb-preview-{{ $name }}" style="font-weight: 600; margin-right: 4px;">{{ $label }}</span>
                        @foreach ($choices as $value => $text)
                            <a href="{{ $links[$name][$value]['url'] }}" class="aeb-preview-choice" aria-current="{{ $links[$name][$value]['current'] ? 'true' : 'false' }}" style="border-radius: 4px; padding: 2px 10px; color: inherit; {{ $links[$name][$value]['current'] ? 'border: 2px solid currentColor; font-weight: 700; text-decoration: underline; text-underline-offset: 3px;' : 'border: 1px solid #9ca3af; text-decoration: none;' }}">{{ $text }}</a>
                        @endforeach
                    </div>
                @endforeach
                <div role="group" aria-labelledby="aeb-preview-download" style="display: flex; gap: 4px; align-items: center;">
                    <span id="aeb-preview-download" style="font-weight: 600; margin-right: 4px;">{{ __('Download') }}</span>
                    <a href="{{ $downloads['html'] }}" download class="aeb-preview-download" style="text-decoration: underline;">{{ __('HTML file') }}</a>
                    <a href="{{ $downloads['text'] }}" download class="aeb-preview-download" style="text-decoration: underline;">{{ __('Text file') }}</a>
                </div>
            </nav>

            @if ($options['view'] === 'text')
                <pre class="text" role="region" aria-label="{{ __('Plain text') }}" tabindex="0" style="white-space: pre-wrap; border: 1px solid #d1d5db; border-radius: 4px; padding: 12px; margin: 0;">{{ $compiled->text }}</pre>
            @else
                <div style="overflow-x: auto;">
                    <iframe title="{{ $frame['title'] }}" sandbox="" referrerpolicy="no-referrer" src="{{ $frame['src'] }}" style="display: block; width: {{ $frame['width'] }}; height: 48rem; margin: 0 auto; border: 1px solid #d1d5db; border-radius: 4px; background: {{ $options['scheme'] === 'dark' ? '#09090b' : '#ffffff' }};"></iframe>
                </div>
            @endif
        </section>
    @endif
</div>
@endsection
