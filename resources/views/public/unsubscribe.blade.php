{{-- The unsubscribe link's page. Its button sends the same one-click POST a mail client sends. --}}
@extends('aether-email-builder::public.layout', ['title' => 'Unsubscribe'])

@section('content')
<h1>Unsubscribe</h1>
<p>Stop receiving {{ $lists === [] ? 'these emails' : implode(', ', $lists) }} at this address.</p>
<form method="post" action="{{ $action }}">
<button type="submit">Unsubscribe</button>
</form>
@endsection
