{{-- The {{ campaigns:form }} subscription form. The honeypot field is hidden from people and assistive technology alike. --}}
<form class="aeb-signup" method="post" action="{{ $action }}">
{{ csrf_field() }}
<input type="hidden" name="site" value="{{ $site }}">
<input type="hidden" name="source" value="{{ $source }}">
@foreach ($lists as $list)
<input type="hidden" name="lists[]" value="{{ $list }}">
@endforeach
<div aria-hidden="true" style="position: absolute; left: -10000px; width: 1px; height: 1px; overflow: hidden;">
<label for="{{ $id }}-{{ $honeypot }}">Leave this empty</label>
<input type="text" id="{{ $id }}-{{ $honeypot }}" name="{{ $honeypot }}" value="" tabindex="-1" autocomplete="off">
</div>
@if ($askName)
<p><label for="{{ $id }}-name">Name (optional)</label><br>
<input type="text" id="{{ $id }}-name" name="name" autocomplete="name" maxlength="200"></p>
@endif
<p><label for="{{ $id }}-email">Email address</label><br>
<input type="email" id="{{ $id }}-email" name="email" autocomplete="email" maxlength="254" required></p>
<p><button type="submit">{{ $button }}</button></p>
<p>You will receive {{ implode(', ', $labels) }}. We will email you to confirm first.</p>
</form>
