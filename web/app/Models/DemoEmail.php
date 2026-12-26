<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * An email in a demo's mailbox (P76, App\Demo\DemoMailbox). There are none in a shop that is no demo.
 *
 * @property CarbonInterface $created_at
 * @property list<string>|null $attachments
 */
class DemoEmail extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['recipient', 'subject', 'html', 'text', 'attachments'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['attachments' => 'array'];
    }

    /**
     * The email as a page for a frame: its links open in the window around it, as they would from a mailbox.
     */
    public function page(): string
    {
        $html = $this->html ?? '<pre style="white-space: pre-wrap">'.e((string) $this->text).'</pre>';
        // Laravel's buttons ask for a window of their own, which the frame wouldn't give them.
        $html = str_replace('target="_blank"', 'target="_top"', $html);
        $base = '<base target="_top">';

        return str_contains($html, '<head>') ? (string) preg_replace('/<head>/', '<head>'.$base, $html, 1) : $base.$html;
    }
}
