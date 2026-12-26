<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SecurityHeaders;
use App\Tools\CheckResult;
use App\Tools\Dns\DnsResult;
use App\Tools\Dns\DnsTool;
use App\Tools\DomainChecks;
use App\Tools\LookupLimits;
use App\Tools\NameInput;
use App\Tools\Tool;
use App\Tools\Whois\WhoisAnswer;
use App\Tools\Whois\WhoisTool;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The free tools (P70): a form, and under it what was found. The name stands in the address (`?name=example.com`), so that a
 * result can be sent to somebody; search engines are asked to leave those pages alone.
 *
 * Only a look-up counts towards the limits, not opening the page, and nobody's look-ups are kept.
 */
class ToolController
{
    public function __construct(private readonly LookupLimits $limits) {}

    public function index(): View
    {
        return view('storefront.tools.index', ['tools' => Tool::cases()]);
    }

    public function dns(Request $request, DnsTool $dns): Response
    {
        $type = strtoupper(self::text($request, 'type'));
        $type = in_array($type, DnsTool::TYPES, true) ? $type : null;

        return $this->answer($request, Tool::Dns, function (string $typed) use ($dns, $type): ?DnsResult {
            $reverse = NameInput::reverse($typed);
            $name = $reverse ?? NameInput::host($typed);

            return $name === null ? null : $dns->look($name, $reverse === null ? $type : 'PTR');
        }, ['type' => $type]);
    }

    public function dnssec(Request $request, DomainChecks $checks): Response
    {
        return $this->answer($request, Tool::Dnssec, fn (string $typed): ?CheckResult => self::with(NameInput::host($typed), $checks->dnssec(...)));
    }

    public function email(Request $request, DomainChecks $checks): Response
    {
        return $this->answer($request, Tool::Email, fn (string $typed): ?CheckResult => self::with(NameInput::host($typed), $checks->email(...)));
    }

    public function whois(Request $request, WhoisTool $whois): Response
    {
        // The reader's browser asks the registry itself, at any of 130 addresses.
        SecurityHeaders::allow('connect-src', SecurityHeaders::ANYWHERE);

        return $this->answer($request, Tool::Whois, fn (string $typed): ?WhoisAnswer => self::with(NameInput::host($typed), $whois->look(...)));
    }

    /**
     * The tool's page: empty, with what the look-up found, or with why there was none.
     *
     * @param  Closure(string): (object|null)  $look  Null when what was typed is no name
     * @param  array<string, mixed>  $more
     */
    private function answer(Request $request, Tool $tool, Closure $look, array $more = []): Response
    {
        $typed = mb_substr(self::text($request, 'name'), 0, NameInput::MOST + 1);
        $result = null;
        $problem = null;
        $status = 200;
        $wait = null;

        if ($typed !== '') {
            $isName = NameInput::host($typed) !== null || ($tool === Tool::Dns && NameInput::reverse($typed) !== null);
            // What is no name costs nobody a question, so it doesn't count.
            $wait = $isName ? $this->limits->take((string) $request->ip()) : null;

            if (! $isName) {
                [$problem, $status] = [__('That isn’t a domain name. Write it like example.com.'), 422];
            } elseif ($wait !== null) {
                [$problem, $status] = [trans_choice('That was a lot of look-ups. You can go on in :count minute.|That was a lot of look-ups. You can go on in :count minutes.', (int) ceil($wait / 60)), 429];
            } else {
                $result = $this->limits->run(fn (): ?object => $look($typed));

                if ($result === null) {
                    [$problem, $status, $wait] = [__('Many people are looking something up right now. Try again in a moment.'), 503, 10];
                }
            }
        }

        $response = response()->view('storefront.tools.'.$tool->value, ['tool' => $tool, 'typed' => $typed, 'result' => $result, 'problem' => $problem] + $more, $status);

        return $wait === null ? $response : $response->header('Retry-After', (string) $wait);
    }

    /**
     * @template T of object
     *
     * @param  Closure(string): T  $look
     * @return T|null
     */
    private static function with(?string $name, Closure $look): ?object
    {
        return $name === null ? null : $look($name);
    }

    private static function text(Request $request, string $key): string
    {
        $value = $request->query($key);

        return is_string($value) ? trim($value) : '';
    }
}
