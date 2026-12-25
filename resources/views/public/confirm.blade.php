{{-- The confirmation link's page. Its button confirms, so opening the link alone subscribes no one. --}}
@extends('aether-email-builder::public.layout', ['title' => 'Confirm your subscription'])

@section('content')
<h1>Confirm your subscription</h1>
<p>Confirm that you want to receive {{ implode(', ', $lists) }} at this address.</p>
<form method="post" action="{{ route('aether-email-builder.signup.confirmed') }}">
{{ csrf_field() }}
<input type="hidden" name="token" value="{{ $token }}">
<button type="submit">Confirm subscription</button>
</form>
@endsection
