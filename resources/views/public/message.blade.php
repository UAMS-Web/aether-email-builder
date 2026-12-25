{{-- A public signup page that says one thing: a heading, paragraphs and an optional link. --}}
@extends('aether-email-builder::public.layout')

@section('content')
<h1>{{ $title }}</h1>
@foreach ($paragraphs as $paragraph)
<p>{{ $paragraph }}</p>
@endforeach
@if ($link)
<p><a href="{{ $link['url'] }}">{{ $link['label'] }}</a></p>
@endif
@endsection
