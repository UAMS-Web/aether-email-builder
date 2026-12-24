{{--
    A campaign's preview page in the Control Panel: its preflight result, the compiled email framed with no scripts, and its plain-text part.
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
        @if ($result->passes())
            <p class="summary">{{ __('Nothing blocks this campaign from being sent.') }}@if ($result->warnings() !== []) {{ __('Read the warnings below before sending.') }}@endif</p>
        @else
            <p class="summary">{{ trans_choice('This campaign cannot be sent until the blocker below is fixed.|This campaign cannot be sent until the :count blockers below are fixed.', count($result->blockers())) }}</p>
        @endif

        @foreach ([__('Blockers') => $result->blockers(), __('Warnings') => $result->warnings()] as $heading => $findings)
            @if ($findings !== [])
                <h3 style="font-size: 1rem; font-weight: 600; margin: 16px 0 8px 0;">{{ $heading }}</h3>
                <ul style="list-style: none; margin: 0; padding: 0;">
                    @foreach ($findings as $finding)
                        <li class="{{ $finding->severity->value }}" style="border-left: 4px solid {{ $finding->severity->value === 'blocker' ? '#b91c1c' : '#92400e' }}; background: {{ $finding->severity->value === 'blocker' ? '#fef2f2' : '#fffbeb' }}; color: #1f2937; border-radius: 4px; margin: 0 0 12px 0; padding: 8px 12px;">
                            <p class="message" style="margin: 0;">{{ $finding->message }}</p>
                            <p class="meta" style="color: #4b5563; font-size: 0.8125rem; margin: 4px 0 0 0;"><code>{{ $finding->rule }}</code>: {{ $finding->authority }}</p>
                        </li>
                    @endforeach
                </ul>
            @endif
        @endforeach
    </section>

    @if ($compiled !== null)
        <section style="margin: 0 0 32px 0;">
            <h2 style="font-size: 1.125rem; font-weight: 600; margin: 0 0 8px 0;">{{ __('Email') }}</h2>
            <p style="margin: 0 0 8px 0;"><strong>{{ __('Subject') }}:</strong> {{ $compiled->subject }}</p>
            <iframe title="{{ __('Email') }}" sandbox="" referrerpolicy="no-referrer" src="{{ cp_route('aether-email-builder.preview.email', ['id' => $entry->id()]) }}" style="width: 100%; height: 48rem; border: 1px solid #d1d5db; border-radius: 4px; background: #ffffff;"></iframe>
        </section>

        <section>
            <h2 style="font-size: 1.125rem; font-weight: 600; margin: 0 0 8px 0;">{{ __('Plain text') }}</h2>
            <pre class="text" style="white-space: pre-wrap; border: 1px solid #d1d5db; border-radius: 4px; padding: 12px; margin: 0;">{{ $compiled->text }}</pre>
        </section>
    @endif
</div>
@endsection
