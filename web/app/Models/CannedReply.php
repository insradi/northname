<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A ready answer for support requests (P58), in English, Finnish and Swedish. Staff pick one when answering, the text
 * in the request's language goes into the answer, and they edit it before sending. {name}, {reference} and {domain}
 * are filled in (App\Helpdesk\SupportDesk::cannedText()).
 *
 * @property string $title
 * @property string $body_en
 * @property string $body_fi
 * @property string $body_sv
 * @property bool $is_active
 */
#[Fillable(['title', 'body_en', 'body_fi', 'body_sv', 'is_active'])]
class CannedReply extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function bodyFor(string $locale): string
    {
        return match ($locale) {
            'fi' => $this->body_fi,
            'sv' => $this->body_sv,
            default => $this->body_en,
        };
    }
}
