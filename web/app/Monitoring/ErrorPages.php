<?php

namespace App\Monitoring;

use App\Models\ErrorPage;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\ViewException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use TypeError;

/**
 * Writes down that somebody got an error instead of an answer (P73): on a page, from a button on one, or as a program that called us.
 * Only the log would know otherwise. Checks\AppErrors tells staff.
 *
 * **It keeps where and what kind, never the error's own words:** those can hold whatever was typed, or a row of the database.
 */
final class ErrorPages
{
    /**
     * For every answer to a request that broke off (bootstrap/app.php).
     */
    public static function answered(Response $response, Throwable $error, Request $request): void
    {
        // 503 is said on purpose: closed for an update, or a setting nobody has entered yet.
        if ($response->getStatusCode() >= 500 && $response->getStatusCode() !== 503) {
            self::note($error, $request);
        }
    }

    /**
     * For every TypeError that is reported. One behind a button on a page is a mistake of ours like any other, but Livewire takes it for
     * a page that was open too long and answers 419.
     */
    public static function reported(TypeError $error): void
    {
        $request = request();

        if (self::isButton($request) && ! config()->boolean('app.debug')) {
            self::note($error, $request);
        }
    }

    private static function note(Throwable $error, Request $request): void
    {
        try {
            $place = Str::limit(self::place($request), 200);
            $kind = Str::limit(self::kind($error), 200);
            $now = now();

            ErrorPage::query()->upsert(
                [['fingerprint' => sha1($place.'|'.$kind), 'place' => $place, 'error' => $kind, 'times' => 1, 'first_at' => $now, 'last_at' => $now]],
                ['fingerprint'],
                ['times' => DB::raw('times + 1'), 'last_at'],
            );
        } catch (Throwable $problem) {
            // The database may be what is broken. The error itself is in the log already.
            report($problem);
        }
    }

    /**
     * The address as the app knows it, "GET /account/domains/{domain}", without what stood in it.
     */
    private static function place(Request $request): string
    {
        if (self::isButton($request)) {
            $snapshot = $request->input('components.0.snapshot');
            $name = is_string($snapshot) ? data_get(json_decode($snapshot, true), 'memo.name') : null;

            // The browser says which part of the page it was, so it is taken only if it can be one.
            return is_string($name) && preg_match('/^[a-z0-9._:-]{1,120}$/iD', $name) === 1 ? "a button or field in {$name}" : 'a button or field on a page';
        }

        $route = $request->route();

        return $request->method().' '.($route instanceof Route ? '/'.ltrim($route->uri(), '/') : '(before it was known which page)');
    }

    private static function isButton(Request $request): bool
    {
        $route = $request->route();

        return $route instanceof Route && $route->named('*livewire.update');
    }

    /**
     * "TypeError in app/Dns/ZonePublisher.php:93": the kind of error, and the place of ours nearest to it, a line or a template.
     */
    private static function kind(Throwable $error): string
    {
        $view = null;

        // Laravel wraps what breaks in a template, once for each template around it. The innermost one is named first.
        while ($error instanceof ViewException && $error->getPrevious() !== null) {
            $view ??= preg_match('~\(View: [^)]*?(resources/views/[\w./-]+)\)~', $error->getMessage(), $found) === 1 ? $found[1] : null;
            $error = $error->getPrevious();
        }

        $lines = [[$error->getFile(), $error->getLine()]];

        foreach ($error->getTrace() as $frame) {
            $lines[] = [$frame['file'] ?? '', $frame['line'] ?? 0];
        }

        $templates = config()->string('view.compiled');
        // Every request passes through our middleware, so a line there tells nothing, unless it broke right there.
        $isOurs = fn (string $file): bool => str_starts_with($file, $templates) || (str_starts_with($file, app_path().'/') && ! str_starts_with($file, app_path('Http/Middleware').'/'));
        [$file, $line] = array_find($lines, fn (array $one): bool => $isOurs($one[0])) ?? $lines[0];

        return class_basename($error).' in '.($view !== null && str_starts_with($file, $templates) ? $view : Str::after($file, base_path().'/').':'.$line);
    }
}
