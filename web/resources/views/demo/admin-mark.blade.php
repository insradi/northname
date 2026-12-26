{{-- The same in the admin (P76). English, like all of it. --}}
@if (\App\Demo\Demo::on())
    <div class="nn-demo-mark">
        <strong>This is a demo.</strong> No domain is registered, no money moves and no email goes out. Connections in Settings aren’t used.
        <a href="{{ route('demo', ['locale' => 'en']) }}">What you can try</a>
    </div>
@endif
