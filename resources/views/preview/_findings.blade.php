{{-- A campaign's preflight result: its summary, then its blockers and warnings, each finding with its rule and authority. Every value is escaped. `$heading` is the tag of the two list headings. --}}
@if ($result->passes())
    <p class="summary">{{ __('Nothing blocks this campaign from being sent.') }}@if ($result->warnings() !== []) {{ __('Read the warnings below before sending.') }}@endif</p>
@else
    <p class="summary">{{ trans_choice('This campaign cannot be sent until the blocker below is fixed.|This campaign cannot be sent until the :count blockers below are fixed.', count($result->blockers())) }}</p>
@endif

@foreach ([__('Blockers') => $result->blockers(), __('Warnings') => $result->warnings()] as $label => $findings)
    @if ($findings !== [])
        <{{ $heading }} style="font-size: 1rem; font-weight: 600; margin: 16px 0 8px 0;">{{ $label }}</{{ $heading }}>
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
