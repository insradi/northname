{{-- The pages of the API's documentation (P74). --}}
<nav class="tabs" aria-label="{{ __('API for developers') }}">
    <a href="{{ route('developers') }}" @if ($current === null) aria-current="page" @endif>{{ __('Introduction') }}</a>
    @foreach ($sections as $key => $name)
        <a href="{{ route('developers.section', ['section' => $key]) }}" lang="en" @if ($current === $key) aria-current="page" @endif>{{ $name }}</a>
    @endforeach
</nav>
