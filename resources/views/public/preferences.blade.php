{{-- The preference center: every list on the allow-list, ticked where the address is subscribed. --}}
@extends('aether-email-builder::public.layout', ['title' => 'Your subscriptions'])

@section('content')
<h1>Your subscriptions</h1>
@if ($notice)
<p class="aeb-notice" role="status">{{ $notice }}</p>
@endif
<form method="post" action="{{ route('aether-email-builder.signup.preferences.update') }}">
{{ csrf_field() }}
<input type="hidden" name="token" value="{{ $token }}">
<fieldset>
<legend>Email you receive</legend>
@foreach ($lists as $list)
<label class="aeb-choice"><input type="checkbox" name="lists[]" value="{{ $list['handle'] }}" @checked($list['subscribed']) @disabled($list['blocked'])> {{ $list['label'] }}@if ($list['blocked']) (unavailable: email to this address could not be delivered)@endif</label>
@endforeach
</fieldset>
<button type="submit">Save</button>
</form>
@endsection
