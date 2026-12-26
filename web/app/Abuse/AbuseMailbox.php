<?php

namespace App\Abuse;

use App\Enums\AbuseCategory;
use App\Helpdesk\Inbound\InboundEmail;
use App\Helpdesk\Inbound\SupportMailbox;
use App\Models\AbuseReport;
use App\Support\Brand;
use App\Support\Localization\Locales;
use Illuminate\Support\Str;

/**
 * Email to abuse@ (P62). When it names a domain of ours, it becomes an abuse report (P48) with the same deadlines as one
 * from the form; a program that reports is as welcome as a person. Anything else goes to support. Staff see the category
 * as guessed from the words, except that whatever speaks of child sexual abuse goes to the restricted queue at once.
 */
class AbuseMailbox
{
    public const REPORTED = 'reported';

    /** Names and addresses looked at in one message. */
    private const MOST = 200;

    private const EVIDENCE = 20000;

    public function __construct(
        private readonly AbuseReports $reports,
        private readonly SupportMailbox $support,
    ) {}

    /**
     * @param  bool  $authentic  The sender's address is really theirs; only then do they get a receipt
     */
    public function receive(string $raw, string $recipient, bool $authentic, bool $spam = false): string
    {
        $email = InboundEmail::parse($raw);
        $said = $email->subject."\n".$email->text;
        $host = $this->hostOfOurs($said);

        if ($host === null) {
            return $this->support->receive($raw, $recipient, $authentic, $spam);
        }

        $this->reports->receive([
            'category' => self::category($said),
            'domain' => $host,
            'evidence' => Str::limit(trim('Subject: '.$email->subject."\n\n".$email->text).($email->attachments > 0 ? "\n\n({$email->attachments} attachment(s), not kept)" : ''), self::EVIDENCE, '…'),
            'name' => $email->fromName !== '' ? Str::limit($email->fromName, 150, '') : null,
            'email' => $email->from,
        ], AbuseReport::SOURCE_EMAIL, Locales::default(), receipt: $authentic && ! $spam && ! $email->automatic);

        return self::REPORTED;
    }

    /**
     * The first host in the text that belongs to a domain of ours. Reports are often written so that nobody clicks by
     * mistake: hxxps://login.example[.]com.
     */
    private function hostOfOurs(string $text): ?string
    {
        $text = (string) preg_replace(['/\bhxxp/i', '/\s?[\[({]\s?(?:\.|dot)\s?[\])}]\s?/i'], ['http', '.'], $text);
        preg_match_all('/(?:[\p{L}\p{N}](?:[\p{L}\p{N}-]{0,61}[\p{L}\p{N}])?\.)+[\p{L}][\p{L}\p{N}-]{1,62}/u', $text, $names);

        foreach (array_slice(array_unique($names[0]), 0, self::MOST) as $name) {
            $host = AbuseReports::host($name);

            if ($host !== null && $host !== Brand::domain() && ! str_ends_with($host, '.'.Brand::domain()) && $this->reports->findDomain($host) !== null) {
                return $host;
            }
        }

        return null;
    }

    private static function category(string $text): AbuseCategory
    {
        return match (true) {
            preg_match('/\bcsa[me]\b|child(?:ren)?[\s-]+(?:sexual|sex|porn)|sexual abuse of (?:a )?child|internet watch foundation|\binhope\b/i', $text) === 1 => AbuseCategory::Csam,
            preg_match('/phish|credential|impersonat/i', $text) === 1 => AbuseCategory::Phishing,
            preg_match('/malware|botnet|trojan|ransomware|command and control/i', $text) === 1 => AbuseCategory::Malware,
            preg_match('/\bspam|unsolicited/i', $text) === 1 => AbuseCategory::Spam,
            preg_match('/trade\s?mark|counterfeit/i', $text) === 1 => AbuseCategory::Trademark,
            default => AbuseCategory::Other,
        };
    }
}
