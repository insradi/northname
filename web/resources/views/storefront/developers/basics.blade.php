{{-- How calls work: the same for all of them. English only. --}}
@php
    $api = config('northname.api');
    $text = \App\Api\Spec\DocText::class;
    $webhooks = route('developers.section', ['section' => 'webhooks']);
@endphp

<nav class="contents" aria-label="On this page">
    <ul>
        <li><a href="#calls">Making a call</a></li>
        <li><a href="#tokens">Tokens and scopes</a></li>
        <li><a href="#answers">Answers</a></li>
        <li><a href="#lists">Lists</a></li>
        <li><a href="#changes">Changes take a moment</a></li>
        <li><a href="#orders">Ordering</a></li>
        <li><a href="#idempotency">Trying again without doing it twice</a></li>
        <li><a href="#limits">Limits</a></li>
        <li><a href="#errors">When a call is refused</a></li>
        <li><a href="#versions">What can change</a></li>
    </ul>
</nav>

<h2 id="calls">Making a call</h2>
<p>All addresses start with <code>{{ url('/api/v1') }}</code>. Send your token in the <code>Authorization</code> header, and a body, where there is one, as JSON. Names, times and texts are in UTF-8. Times are in UTC, and amounts in euro cents.</p>
<p>The examples in PHP use this function:</p>
<pre tabindex="0"><code>function api(string $method, string $address, ?array $body = null, ?string $key = null): mixed
{
    $headers = ['Authorization: Bearer '.getenv('TOKEN')];

    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
    }

    if ($key !== null) {
        $headers[] = 'Idempotency-Key: '.$key;
    }

    $call = curl_init('{{ url('/api/v1') }}'.$address);
    curl_setopt_array($call, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $body === null ? null : json_encode($body),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 90,
    ]);

    $answer = curl_exec($call);

    if ($answer === false) {
        throw new RuntimeException('No answer: '.curl_error($call));
    }

    $data = json_decode($answer, true);

    if (curl_getinfo($call, CURLINFO_RESPONSE_CODE) >= 300) {
        throw new RuntimeException($data['error']['code'].': '.$data['error']['message']);
    }

    return $data ?? $answer;
}</code></pre>

<h2 id="tokens">Tokens and scopes</h2>
<p>You make tokens in <a href="{{ route('account.api') }}">your account</a>. A token works in one account, acts as the person who made it, and can never do more than they can. Give each program a token of its own, so that you can revoke one without stopping the others.</p>
<ul>
    @foreach ($scopes as $scope => $label)
        <li><code>{{ $scope }}</code>: {{ lcfirst($label) }}.</li>
    @endforeach
</ul>
<p>Moving a domain to another account here, and changing its holder, ask for a password, so they are done in the client area.</p>

<h2 id="answers">Answers</h2>
<p>What you asked for is under <code>data</code>. Every answer has an <code>X-Request-Id</code> header; quote it when you ask us about a call.</p>

<h2 id="lists">Lists</h2>
<p>A list comes a page at a time: {{ $api['page_size'] }} things, or as many as <code>limit</code> says, up to {{ $api['max_page_size'] }}. When there is more, <code>next_cursor</code> has a value; send it as <code>cursor</code> to go on. What comes or goes meanwhile neither repeats nor hides anything else.</p>
<pre tabindex="0"><code>$cursor = null;

do {
    $page = api('GET', '/domains?limit=100'.($cursor === null ? '' : '&amp;cursor='.$cursor));

    foreach ($page['data'] as $domain) {
        echo $domain['name'], ' ', $domain['expires_at'], "\n";
    }

    $cursor = $page['next_cursor'];
} while ($cursor !== null);</code></pre>

<h2 id="changes">Changes take a moment</h2>
<p>Changes to a domain are made by its registry, so the answer is 202 and a <code>Change</code> that is <code>in_progress</code>. Most are over within a minute. Look at the change again until <code>finished_at</code> has a value, and see whether its <code>status</code> is <code>done</code> or <code>failed</code>. When one has failed, nothing was changed: write to us with its <code>id</code>, and we look into it.</p>
<p>If your account has the change delay on, nameservers, transfer keys and unlocking wait for the owners, who get an email: the change is <code>waiting_for_owners</code>. When things are already as you want them, the answer is 200 and <code>unchanged</code>.</p>
<p>Changes to DNS records are different: they are saved at once, and the nameservers have them within a minute or two.</p>

<h2 id="orders">Ordering</h2>
<p>Orders are paid from the account’s credit, which you add in the client area. This is how to register a name:</p>
<ol>
    <li>Check that it is free, and what it costs: <code>/availability</code>.</li>
    <li>See what the order has to accept: <code>/agreements</code>. Read it once; then send the keys with each order. <code>start_now</code> asks us to begin at once, and gives up your right to withdraw from the order when it is done, because a registration can’t be undone.</li>
    <li>Choose who holds the domain: one of your <code>/contacts</code>.</li>
    <li>Order, with the price you expect in <code>total_cents</code>. If it is something else by then, nothing is ordered, and <code>details.total_cents</code> has the new one.</li>
    <li>Follow the order, or let a <a href="{{ $webhooks }}">webhook</a> tell you.</li>
</ol>
<p>An order is all or nothing when you place it. After that each domain goes its own way: one that comes to nothing is refunded to your credit. We sometimes look at an order before we carry it out; it is then <code>being_checked</code>.</p>

<h2 id="idempotency">Trying again without doing it twice</h2>
<p>When the line breaks you can’t know whether a call got through. Send an <code>Idempotency-Key</code> header with everything that changes something, a new value for each thing you do. If you send the same call again with the same key, it isn’t done a second time: you get the first answer, with the header <code>Idempotency-Replayed: true</code>. We remember keys for {{ $api['idempotency_hours'] }} hours. Orders are refused without one.</p>
<p>A refusal isn’t remembered, because nothing was done, so you can use the same key once you have put right what was wrong.</p>

<h2 id="limits">Limits</h2>
<p>A token can make {{ $api['calls_per_token'] }} calls a minute, and all tokens of an account together {{ $api['calls_per_account'] }}. Some calls have a narrower limit for the whole account: {{ $budgets['orders'] }} orders, {{ $budgets['availability'] }} checks of whether names are free, and {{ $budgets['transfer_keys'] }} readings of transfer keys. The headers <code>RateLimit-Limit</code>, <code>RateLimit-Remaining</code> and <code>RateLimit-Reset</code> tell how you stand. When you are over a limit you get 429, and <code>Retry-After</code> says how many seconds to wait. So you do when you send an order while another one of the account is still being placed: they go one after the other.</p>

<h2 id="errors">When a call is refused</h2>
<p>You get a status of 400 or more, and always this:</p>
<pre tabindex="0"><code>{
    "error": {
        "code": "validation_failed",
        "message": "nameservers: It has to have at least 2 of them.",
        "fields": {
            "nameservers": ["It has to have at least 2 of them."]
        },
        "details": null,
        "request_id": "0199a7c4-0000-7000-8000-000000000000"
    }
}</code></pre>
<p>Have your program look at <code>code</code>. The message is for people, and we may word it better one day.</p>
<div class="table-wrap" tabindex="0" role="group" aria-label="Codes">
    <table class="fields">
        <caption class="visually-hidden">Codes</caption>
        <thead>
            <tr>
                <th scope="col">Code</th>
                <th scope="col">What it means</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($codes as $code)
                <tr id="{{ $code->value }}">
                    <th scope="row"><code>{{ $code->value }}</code> <small>{{ $code->status() }}</small></th>
                    <td>{{ $text::html($code->meaning()) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

<h2 id="versions">What can change</h2>
<p>This is version 1. Without a new version we may add calls, fields, values, codes and events, so have your program ignore what it doesn’t know. What is there keeps its name and its meaning.</p>
