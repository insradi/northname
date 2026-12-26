<?php

namespace Tests\Support;

use App\NameWatch\Rdap\PublicHost;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * The public record as a test wants it (P65): IANA's list of servers, the registries' RDAP servers and the registrars' own.
 * A name nobody was given is "not found". Remembers which host was asked and when, by the test's clock.
 */
final class FakeRdap
{
    /** Ending => its registry's server */
    public const SERVERS = [
        'fi' => 'https://rdap.fi/rdap/rdap/',
        'com' => 'https://rdap.registry.test/com/v1/',
        'xyz' => 'https://rdap.centralnic.com/xyz/',
    ];

    /** @var array<string, array<string, mixed>> Address => answer */
    private array $answers = [];

    /** @var array<string, array{0: int, 1: array<string, string>}> Host => what it says to everything: status (0 = nothing at all) and headers */
    private array $refusals = [];

    /** @var list<array{host: string, at: int}> */
    public array $asked = [];

    public static function install(): self
    {
        $fake = new self;
        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => $fake->answer($request));

        // Registrars' servers are looked up before they are asked: one of them leads into our own network.
        app()->instance(PublicHost::class, new class extends PublicHost
        {
            public function address(string $host): ?string
            {
                return $host === 'inside.registrar.test' ? null : '198.51.100.7';
            }
        });

        return $fake;
    }

    /**
     * Somebody has the name.
     *
     * @param  list<string>  $statuses
     * @param  string|null  $registrar  The host of its registrar's own server
     */
    public function registered(string $name, ?string $expires, array $statuses = ['active'], ?string $registrar = null, string $since = '2019-05-01T08:00:00Z'): self
    {
        $this->answers[self::address($name)] = [
            'objectClassName' => 'domain',
            'ldhName' => strtoupper($name),
            'status' => $statuses,
            'events' => array_values(array_filter([
                ['eventAction' => 'registration', 'eventDate' => $since],
                $expires === null ? null : ['eventAction' => 'expiration', 'eventDate' => $expires],
                ['eventAction' => 'last update of RDAP database', 'eventDate' => '2027-03-10T00:00:00Z'],
            ])),
            'links' => array_values(array_filter([
                ['rel' => 'self', 'type' => 'application/rdap+json', 'href' => self::address($name)],
                $registrar === null ? null : ['rel' => 'related', 'type' => 'application/rdap+json', 'href' => "https://{$registrar}/domain/".strtoupper($name)],
            ])),
            // Never to be read, kept or shown.
            'entities' => [['objectClassName' => 'entity', 'roles' => ['registrant'], 'vcardArray' => ['vcard', [['fn', [], 'text', 'Salainen Haltija']]]]],
        ];

        return $this;
    }

    /**
     * What the name's registrar says about when it ends; null when it says nothing of it.
     */
    public function registrarSays(string $registrar, string $name, ?string $expires): self
    {
        $this->answers["https://{$registrar}/domain/".strtoupper($name)] = [
            'objectClassName' => 'domain',
            'status' => ['client transfer prohibited'],
            'events' => $expires === null ? [] : [['eventAction' => 'registrar expiration', 'eventDate' => $expires]],
        ];

        return $this;
    }

    public function nobody(string $name): self
    {
        unset($this->answers[self::address($name)]);

        return $this;
    }

    /**
     * @param  array<string, string>  $headers
     */
    public function refuses(string $host, int $status, array $headers = []): self
    {
        $this->refusals[$host] = [$status, $headers];

        return $this;
    }

    public function answersAgain(string $host): self
    {
        unset($this->refusals[$host]);

        return $this;
    }

    /**
     * How often a host was asked.
     */
    public function questions(string $host): int
    {
        return count(array_filter($this->asked, fn (array $question): bool => $question['host'] === $host));
    }

    private function answer(Request $request): PromiseInterface
    {
        $host = (string) parse_url($request->url(), PHP_URL_HOST);
        $list = $host === 'data.iana.org';

        if (! $list) {
            $this->asked[] = ['host' => $host, 'at' => (int) now()->getTimestampMs()];
        }

        if (isset($this->refusals[$host])) {
            [$status, $headers] = $this->refusals[$host];

            return $status === 0
                ? Http::failedConnection('cURL error 28: Operation timed out')($request)
                : Http::response('<html>No.</html>', $status, $headers);
        }

        if ($list) {
            return Http::response(['services' => [
                ...array_map(fn (string $ending, string $server): array => [[$ending], [$server]], array_keys(self::SERVERS), self::SERVERS),
                // Nothing goes over plain http.
                [['org'], ['http://rdap.org-registry.test/']],
            ]]);
        }

        $answer = $this->answers[$request->url()] ?? null;

        return $answer === null ? Http::response('HTTP status 404', 404) : Http::response($answer, 200, ['Content-Type' => 'application/rdap+json']);
    }

    private static function address(string $name): string
    {
        return self::SERVERS[substr($name, strrpos($name, '.') + 1)].'domain/'.$name;
    }
}
