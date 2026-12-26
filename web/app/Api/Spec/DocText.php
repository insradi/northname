<?php

namespace App\Api\Spec;

use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * The descriptions' own words on a page (P74): what stands between backticks is code, as in the OpenAPI file.
 */
final class DocText
{
    public static function html(string $text): HtmlString
    {
        return new HtmlString((string) preg_replace('/`([^`]+)`/', '<code>$1</code>', e($text)));
    }

    /**
     * Where a shape stands on its page: "DomainDetail" is at #domain-detail.
     */
    public static function anchor(string $shape): string
    {
        return Str::kebab(rtrim($shape, '[]'));
    }
}
