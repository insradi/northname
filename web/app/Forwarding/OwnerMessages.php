<?php

namespace App\Forwarding;

use App\ClientArea\ClientAreaProblem;
use App\Enums\AccountRole;
use App\Models\Domain;
use App\Notifications\MessageToOwner;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Messages to the owner of a domain that is for sale (P61), from the form behind its page. They go to the account's
 * owners by email and are kept nowhere. Whoever writes never learns the owner's address from us: only an answer shows it.
 */
class OwnerMessages
{
    private const DAY = 86400;

    /**
     * The domain by the name its page was opened with (www too). The form is open only while that page is shown and says
     * the domain is for sale.
     */
    public static function domainForSale(string $name): ?Domain
    {
        $name = LocaleFormat::domainToAscii($name);

        if ($name === null || ! WebForwards::offered()) {
            return null;
        }

        return app(WebHosts::class)->forSale([$name, (string) preg_replace('/^www\./', '', $name)]);
    }

    /**
     * @throws ClientAreaProblem When the domain or the address has had enough messages for a day
     */
    public function send(Domain $domain, string $name, string $email, string $message): void
    {
        $limits = [
            'owner-message:domain:'.$domain->id => config()->integer('northname.forwarding.messages_per_domain_per_day'),
            'owner-message:from:'.hash('sha256', mb_strtolower($email)) => config()->integer('northname.forwarding.messages_per_email_per_day'),
        ];

        foreach ($limits as $key => $most) {
            if (RateLimiter::tooManyAttempts($key, $most)) {
                throw new ClientAreaProblem(__('No more messages can be sent today. Try again tomorrow.'));
            }
        }

        foreach (array_keys($limits) as $key) {
            RateLimiter::hit($key, self::DAY);
        }

        $owners = $domain->account()->firstOrFail()->users()->wherePivot('role', AccountRole::Owner->value)->get();
        Notification::send($owners, new MessageToOwner($domain->name, trim($name), trim($email), trim($message)));

        // That it happened, not who wrote or what: the message is the owner's.
        Audit::record('web.message_to_owner', null, ['domain' => $domain->name], $domain->account_id);
    }
}
