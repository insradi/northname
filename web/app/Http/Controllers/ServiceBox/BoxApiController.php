<?php

namespace App\Http\Controllers\ServiceBox;

use App\Mail\Inbound\ShopMail;
use App\ServiceBox\ServiceBox;
use App\Support\ServerRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the service box says to the app, through its own WireGuard link: how it is, every half minute (P60), and the mail
 * to the shop itself (P62).
 */
class BoxApiController
{
    /**
     * One message to one of the shop's own addresses, as the box took it. The box's Postfix keeps it until this answers
     * with 200, or with 422 for one that nobody can use.
     */
    public function mail(Request $request, ShopMail $mail): JsonResponse
    {
        if (! ServiceBox::inUse() || ! ServerRole::ownsServer()) {
            return new JsonResponse(['error' => 'not_in_use'], 409);
        }

        $data = $request->validate([
            'sender' => ['present', 'nullable', 'string', 'max:512'],
            'recipient' => ['required', 'string', 'max:512'],
            'route' => ['nullable', 'string', 'regex:/^[ro]\d{1,18}$/D'],
            'authentic' => ['required', 'boolean'],
            'spam' => ['required', 'boolean'],
            'raw' => ['required', 'string'],
        ]);
        $raw = base64_decode((string) $data['raw'], true);

        if ($raw === false || trim($raw) === '') {
            return new JsonResponse(['error' => 'unreadable'], 422);
        }

        $route = is_string($data['route'] ?? null) ? $data['route'] : null;

        return new JsonResponse(['done' => $mail->receive($raw, (string) $data['recipient'], (bool) $data['authentic'], (bool) $data['spam'], $route)]);
    }

    public function sync(Request $request, ServiceBox $box): JsonResponse
    {
        // One box, one master: the environment that owns the server (nginx sends the call there).
        if (! ServiceBox::inUse() || ! ServerRole::ownsServer()) {
            return new JsonResponse(['error' => 'not_in_use'], 409);
        }

        /** @var array{agent_version: string, applied_version: ?string, error: ?string, services?: array<string, bool>, certificates?: list<array<string, mixed>>, certificates_wanted?: ?int, certificates_working?: ?int, mail_queue?: ?int, mail_late?: ?int, mail_late_reason?: ?string, failed_units?: list<string>, disk_free_percent?: ?int, mail_events?: list<array{id: string, at: int, route?: ?string, recipient?: ?string, sender_domain?: ?string, verdict: string, detail?: ?string}>} $report */
        $report = $request->validate([
            'agent_version' => ['required', 'string', 'max:20'],
            'applied_version' => ['present', 'nullable', 'string', 'regex:/^[0-9a-f]{16}$/'],
            'error' => ['present', 'nullable', 'string', 'max:1000'],
            'services' => ['array', 'max:20'],
            'services.*' => ['boolean'],
            'certificates' => ['array', 'max:1000'],
            'certificates.*.host' => ['required', 'string', 'max:253'],
            'certificates.*.state' => ['required', 'string', 'in:ok,waiting,failed'],
            'certificates.*.expires_at' => ['nullable', 'date'],
            'certificates.*.error' => ['nullable', 'string', 'max:300'],
            'certificates_wanted' => ['nullable', 'integer', 'min:0'],
            'certificates_working' => ['nullable', 'integer', 'min:0'],
            'mail_queue' => ['nullable', 'integer', 'min:0'],
            'mail_late' => ['nullable', 'integer', 'min:0'],
            'mail_late_reason' => ['nullable', 'string', 'max:300'],
            'failed_units' => ['array', 'max:50'],
            'failed_units.*' => ['string', 'max:200'],
            'disk_free_percent' => ['nullable', 'integer', 'between:0,100'],
            'mail_events' => ['array', 'max:1000'],
            'mail_events.*.id' => ['required', 'string', 'max:32'],
            'mail_events.*.at' => ['required', 'integer', 'min:0'],
            'mail_events.*.route' => ['nullable', 'string', 'max:20'],
            'mail_events.*.recipient' => ['present', 'nullable', 'string', 'max:512'],
            'mail_events.*.sender_domain' => ['nullable', 'string', 'max:512'],
            'mail_events.*.verdict' => ['required', 'string', 'max:20'],
            'mail_events.*.detail' => ['nullable', 'string', 'max:1000'],
        ]);

        // The configuration carries the SMTP password: signed, inside the tunnel, and kept by nobody on the way.
        return (new JsonResponse($box->sync($report)))->withHeaders(['Cache-Control' => 'no-store']);
    }
}
