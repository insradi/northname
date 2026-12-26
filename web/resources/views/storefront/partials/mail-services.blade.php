{{-- The email services whose records we can set up (P63), in the guide about email as [[mail-services]]. --}}
@php($services = app(\App\Dns\Templates\TemplateLibrary::class)->inCategory(\App\Enums\DnsTemplateCategory::Email))
<p>{{ implode(', ', array_map(fn ($template) => $template->serviceName, $services)) }}.</p>
