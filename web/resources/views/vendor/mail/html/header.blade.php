{{-- Northname's own email header (P46): the logo instead of Laravel's plain text name. --}}
@props(['url'])
@if (\App\Demo\Demo::on())
<tr>
<td style="padding: 16px 12px 0; text-align: center; font-size: 14px; color: #9B4332;">{{ __('This email comes from a demo. Nothing in it is real.') }}</td>
</tr>
@endif
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
{{-- Sized inline: the default theme's .logo class is square, and mail clients ignore most stylesheets anyway. --}}
<img src="{{ \App\Support\Brand::emailLogo() }}" alt="{{ config('app.name') }}" width="220" style="width: 220px; max-width: 70%; height: auto; border: 0;">
</a>
</td>
</tr>
