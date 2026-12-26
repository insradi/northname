{{-- Webhooks: setting one up, checking that a delivery is ours, and the events. English only. --}}
@php
    $config = config('northname.webhooks');
    $examples = \App\Api\Spec\Examples::class;
    $fields = \App\Api\Spec\FieldList::class;
    $shapes = \App\Api\Spec\Shapes::class;
    $text = \App\Api\Spec\DocText::class;
    $example = \App\Enums\WebhookEventType::DomainRegistered;
    $page = fn (string $section): string => route('developers.section', ['section' => $section]);
    // What is described with the calls is found there; the rest is at the end of this page.
    $pages = ['Domain' => $page('domains'), 'Order' => $page('orders'), 'ZoneChange' => $page('dns')];
@endphp

<p>A webhook is an address of yours that we call when something happens in your account. Set it up in <a href="{{ route('account.api') }}">your account</a>: name the address, choose the events, and copy the secret we show you once. “Send a test” there tries it out.</p>

<h2 id="deliveries">What we send</h2>
<p>A POST with a JSON body, to an address that starts with <code>https://</code> and has a valid certificate, on port {{ implode(' or ', $config['ports']) }}. Answer with any 2xx status within {{ $config['timeout_seconds'] }} seconds, and do the work after that. We don’t read what you answer, and don’t follow redirects.</p>
<p>If you don’t answer so, we try again after a minute, then with longer and longer pauses, {{ count($config['retry_after']) + 1 }} times in about a day. Events can come twice and in another order than they happened, so remember the <code>id</code> of those you have handled, and look a thing up when its state matters. When nothing has got through for {{ $config['switch_off_after_days'] }} days we switch the webhook off and email you. The log in your account shows each delivery for {{ config('northname.retention.webhook_log_days') }} days, and can send it again.</p>
<pre tabindex="0"><code>{{ $examples::json($shapes::delivery($example)) }}</code></pre>

<h2 id="signature">Checking that it is from us</h2>
<p>Anybody can call your address, so check the signature before you believe what it says. We use the open <a href="https://www.standardwebhooks.com/" rel="noopener">Standard Webhooks</a> scheme, and there are libraries for it in most languages. Three headers belong to it:</p>
<ul>
    <li><code>webhook-id</code>: the event, the same at every try.</li>
    <li><code>webhook-timestamp</code>: when this try was sent, in seconds since 1970. Turn down what is older than five minutes, so that nobody can send you an old one again.</li>
    <li><code>webhook-signature</code>: <code>v1,</code> and the signature in base64: an HMAC with SHA-256 of the ID, the timestamp and the body as it came, joined with full stops. The key is your secret without <code>whsec_</code>, decoded from base64. After you make a new secret there are two for {{ $config['old_secret_hours'] }} hours, with a space between them; one that fits is enough.</li>
</ul>
<pre tabindex="0"><code>function isFromUs(string $body, string $secret): bool
{
    $id = $_SERVER['HTTP_WEBHOOK_ID'] ?? '';
    $time = $_SERVER['HTTP_WEBHOOK_TIMESTAMP'] ?? '';
    $key = base64_decode(substr($secret, strlen('whsec_')));
    $expected = 'v1,'.base64_encode(hash_hmac('sha256', "$id.$time.$body", $key, true));

    if (abs(time() - (int) $time) > 300) {
        return false;
    }

    foreach (explode(' ', $_SERVER['HTTP_WEBHOOK_SIGNATURE'] ?? '') as $signature) {
        if (hash_equals($expected, $signature)) {
            return true;
        }
    }

    return false;
}

$body = file_get_contents('php://input');

if (! isFromUs($body, getenv('WEBHOOK_SECRET'))) {
    http_response_code(401);
    exit;
}

$event = json_decode($body, true);</code></pre>

<h2 id="events">The events</h2>
<p>What is in <code>data</code> has the same fields as the answers of the API: we may add some, so ignore those you don’t know.</p>
@foreach ($events as $event)
    <h3 id="{{ $event->value }}"><code>{{ $event->value }}</code></h3>
    <p>{{ $text::html($event->about()) }}</p>
    @include('storefront.developers.fields', ['caption' => 'In data', 'rows' => $fields::of($shapes::events()[$event->value]), 'optional' => true])
@endforeach
@foreach (['Payment', 'Refund'] as $name)
    <h3 id="{{ $text::anchor($name) }}">{{ $name }}</h3>
    <p>{{ $text::html($shapes::all()[$name]['description']) }}</p>
    @include('storefront.developers.fields', ['caption' => $name, 'rows' => $fields::of($shapes::all()[$name]), 'optional' => false])
@endforeach
