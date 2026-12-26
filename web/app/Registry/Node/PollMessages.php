<?php

namespace App\Registry\Node;

use App\Enums\RegistryBackend;
use App\Models\Domain;
use App\Models\RegistryCheck;
use App\Models\RegistryPollMessage;
use App\Models\User;
use App\Registry\Reconciliation\RegistryReconciliation;
use App\Support\Audit;
use Filament\Notifications\Notification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Messages from Traficom's EPP poll queue, forwarded by the worker on node (P26). The worker acknowledges a message
 * at Traficom only after this has stored it.
 *
 * Most messages echo what Northname itself just did ("Domain created", "Contact updated"); they are only kept.
 * Anything else can mean the registry changed a domain on its own (a transfer away, a deletion, a status change),
 * so staff are told and, for a domain in the app, it is checked against the registry at once (P43): whatever
 * differs shows up in Admin → Registry → Registry drift, to accept or dismiss, rather than being copied over unseen.
 */
class PollMessages
{
    /** Notices that only repeat a change Northname made itself. */
    public const ECHOES = [
        'contact created', 'contact updated', 'contact deleted',
        'domain created', 'domain updated', 'domain renewed',
        'host created', 'host updated', 'host deleted',
    ];

    public function __construct(private readonly RegistryReconciliation $reconciliation) {}

    /**
     * @param  array{message_id: string, text: string, queued_at?: string|null, object?: string|null, remaining?: int|null}  $data
     * @return 'accepted'|'duplicate'
     */
    public function receive(array $data): string
    {
        $object = isset($data['object']) && $data['object'] !== '' ? $data['object'] : null;
        $domainName = $object !== null && str_contains($object, '.') ? Str::lower($object) : null;

        try {
            $message = RegistryPollMessage::create([
                'backend' => RegistryBackend::FiEpp,
                'message_id' => $data['message_id'],
                'domain_name' => $domainName,
                'type' => Str::limit(Str::slug($data['text'], '_'), 50, '') ?: 'message',
                'payload' => [
                    'text' => $data['text'],
                    'object' => $object,
                    'queued_at' => $data['queued_at'] ?? null,
                    'remaining' => $data['remaining'] ?? null,
                ],
                'received_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return 'duplicate';
        }

        $this->process($message, $data['text'], $object, $domainName);

        return 'accepted';
    }

    private function process(RegistryPollMessage $message, string $text, ?string $object, ?string $domainName): void
    {
        if (in_array(Str::lower(trim($text)), self::ECHOES, true)) {
            $message->update(['processed_at' => now()]);

            return;
        }

        $domain = $domainName === null ? null : Domain::query()->where('name', $domainName)->first();

        if ($domain !== null) {
            $this->reconciliation->checkDomain($domain, RegistryCheck::POLL);
        }

        Audit::record('registry.poll_message', null, [
            'message' => $message->message_id,
            'text' => Str::limit($text, 200),
            'object' => $object,
        ], $domain?->account_id);

        $staff = User::query()->where('is_staff', true)->get();

        if ($staff->isNotEmpty()) {
            Notification::make()
                ->info()
                ->title('Traficom: '.Str::limit($text, 80))
                ->body(($object ?? 'No object named').($domain === null ? '' : ' — the domain is being checked against the registry; anything that differs appears under Registry → Registry drift.'))
                ->sendToDatabase($staff);
        }

        $message->update(['processed_at' => now()]);
    }
}
