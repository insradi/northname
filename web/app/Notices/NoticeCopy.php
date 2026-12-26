<?php

namespace App\Notices;

use App\Models\CustomerNotice;
use App\Notifications\CustomerNoticeEmail;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * The email customers will get, for the staff member who wrote it (P56). It only goes to their own address, so it leaves where
 * email is held back too (App\Mail\DeliveryRules).
 */
class NoticeCopy extends CustomerNoticeEmail
{
    public function __construct(CustomerNotice $notice)
    {
        parent::__construct($notice);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = parent::toMail($notifiable);

        return $message->subject('[Copy for you] '.$message->subject);
    }
}
