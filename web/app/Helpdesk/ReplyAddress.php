<?php

namespace App\Helpdesk;

use App\Models\SupportTicket;
use App\Settings\Groups\EmailSettings;
use Illuminate\Support\Str;

/**
 * The reply address of a support request's emails (P58): the support address with the request's token after a plus,
 * support+token@northname.example, so an emailed reply finds its request whatever the customer does to the subject. Null
 * while Settings → Email has no support address, that is until something receives email there (P62).
 */
final class ReplyAddress
{
    public static function for(SupportTicket $ticket): ?string
    {
        $address = app(EmailSettings::class)->supportAddress();

        if ($address === null) {
            return null;
        }

        return Str::before($address, '@').'+'.$ticket->reply_token.'@'.Str::after($address, '@');
    }

    /**
     * The request whose token one of these addresses carries.
     *
     * @param  list<string>  $addresses
     */
    public static function ticketIn(array $addresses): ?SupportTicket
    {
        $support = app(EmailSettings::class)->supportAddress();

        if ($support === null) {
            return null;
        }

        $pattern = '/^'.preg_quote(Str::before($support, '@'), '/').'\+([a-z0-9]{24})@'.preg_quote(Str::after($support, '@'), '/').'$/';

        foreach ($addresses as $address) {
            if (preg_match($pattern, mb_strtolower(trim($address)), $match) === 1) {
                return SupportTicket::query()->where('reply_token', $match[1])->first();
            }
        }

        return null;
    }

    public static function threadsByEmail(): bool
    {
        return app(EmailSettings::class)->supportAddress() !== null;
    }
}
