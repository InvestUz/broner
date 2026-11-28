{{-- Language switcher: the page reloads in the chosen language and remembers it. --}}
<span {{ $attributes->class('lang') }} role="group" aria-label="{{ __('Language') }}">
    @foreach (['uz' => 'UZ', 'ru' => 'RU', 'en' => 'EN'] as $code => $label)
        <a href="{{ route('locale', $code) }}" @class(['lang-on' => app()->getLocale() === $code]) @if (app()->getLocale() === $code) aria-current="true" @endif hreflang="{{ $code }}">{{ $label }}</a>
    @endforeach
</span>
