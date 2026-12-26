<?php

namespace App\Http\Middleware;

use App\Settings\Groups\PaymentSettings;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a browser may do with our pages (P51): load scripts, styles and pictures from this site only, send forms here only, and
 * show a page in nobody's frame. So if somebody ever managed to get markup into a page, it couldn't run, load or send anything.
 *
 * The storefront and the client area have no scripts in their pages, so theirs is strict: Livewire uses its build that needs no
 * eval (`livewire.csp_safe`), and the few style and script tags a page has carry a number used once. The admin panel (Filament)
 * and Horizon are built on scripts in the page. There those may run, but still can't load from anywhere else or send anything there.
 *
 * A page that needs more says so with allow(), such as the WHOIS lookup, where the reader's browser asks a registry.
 */
class SecurityHeaders
{
    private const MORE = 'security-headers.more';

    public const ANYWHERE = 'https:';

    public const STYLES_IN_THE_PAGE = "'unsafe-inline'";

    private const FEATURES = ['accelerometer', 'browsing-topics', 'camera', 'display-capture', 'geolocation', 'gyroscope', 'magnetometer', 'microphone', 'midi', 'payment', 'usb'];

    public function handle(Request $request, Closure $next): Response
    {
        $isAdmin = $request->is('admin', 'admin/*', 'horizon', 'horizon/*');
        config(['livewire.csp_safe' => self::withoutEval($request, $isAdmin)]);
        $nonce = $isAdmin ? null : Vite::useCspNonce();

        $response = $next($request);

        if (! str_starts_with((string) $response->headers->get('Content-Type', 'text/html'), 'text/html')) {
            return $response;
        }

        $response->headers->set('Content-Security-Policy', self::policy($request, $nonce));
        $response->headers->set('Permissions-Policy', implode(', ', array_map(fn (string $feature): string => "{$feature}=()", self::FEATURES)));

        // A service that opens our Domain Connect page (P63) in a window of its own waits for that window, and somebody who has to
        // sign in first comes through the sign-in pages. Everywhere else nobody else's page keeps a hold on ours. Browsers want HTTPS for
        // this one, and complain about it without.
        if ($request->isSecure() && ($isAdmin || ($request->is('account', 'account/*') && ! $request->is('account/domain-connect/*')))) {
            $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        }

        return $response;
    }

    /**
     * What this page needs besides, such as allow('connect-src', self::ANYWHERE).
     */
    public static function allow(string $directive, string ...$sources): void
    {
        $more = request()->attributes->get(self::MORE, []);
        $more[$directive] = [...($more[$directive] ?? []), ...$sources];
        request()->attributes->set(self::MORE, $more);
    }

    /**
     * Livewire has one address for its script, and decides there which build it hands out. The page has put its choice at the end of
     * the address.
     */
    private static function withoutEval(Request $request, bool $isAdmin): bool
    {
        if (! str_ends_with($request->path(), '.js')) {
            return ! $isAdmin;
        }

        $id = $request->query('id');

        return is_string($id) && str_ends_with($id, '-csp');
    }

    private static function policy(Request $request, ?string $nonce): string
    {
        $own = $nonce === null ? self::STYLES_IN_THE_PAGE : "'nonce-{$nonce}'";
        $policy = [
            'default-src' => ["'self'"],
            'script-src' => $nonce === null ? ["'self'", $own, "'unsafe-eval'"] : ["'self'", $own],
            'style-src' => ["'self'", $own],
            'img-src' => ["'self'", 'data:', ...($nonce === null ? ['blob:'] : [])],
            'font-src' => ["'self'", 'data:'],
            'connect-src' => ["'self'"],
            'object-src' => ["'none'"],
            'base-uri' => ["'self'"],
            // Chromium holds a form to this wherever its answer leads, and paying leads to a payment service.
            'form-action' => ["'self'", ...($request->is('account', 'account/*') ? self::paymentServices() : [])],
            'frame-ancestors' => ["'none'"],
        ];

        foreach ($request->attributes->get(self::MORE, []) as $directive => $sources) {
            $policy[$directive] = [...$policy[$directive], ...$sources];
        }

        // Beside a number used once, browsers don't look at 'unsafe-inline'.
        if ($nonce !== null && in_array(self::STYLES_IN_THE_PAGE, $policy['style-src'], true)) {
            $policy['style-src'] = array_values(array_diff($policy['style-src'], [$own]));
        }

        return implode('; ', array_map(fn (string $directive, array $sources): string => $directive.' '.implode(' ', $sources), array_keys($policy), $policy));
    }

    /**
     * @return list<string>
     */
    private static function paymentServices(): array
    {
        $settings = app(PaymentSettings::class);
        $btcpay = parse_url((string) $settings->value('btcpay_url'));
        $services = filled($settings->value('paypal_client_id')) ? ['https://*.paypal.com'] : [];

        if (is_array($btcpay) && isset($btcpay['host']) && ($btcpay['scheme'] ?? '') === 'https') {
            $services[] = 'https://'.$btcpay['host'].(isset($btcpay['port']) ? ":{$btcpay['port']}" : '');
        }

        return $services;
    }
}
