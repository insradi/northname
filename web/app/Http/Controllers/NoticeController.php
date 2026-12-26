<?php

namespace App\Http\Controllers;

use App\Models\CustomerNotice;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * A notice to customers (P56) as a page of its own, in the reader's language: the emails link to it, and so does the line on
 * every page while it stands on the site. The same for everybody, so its address is no secret.
 */
class NoticeController
{
    public function __invoke(Request $request): View
    {
        $uuid = $request->route('notice');
        $notice = is_string($uuid) ? CustomerNotice::query()->where('uuid', $uuid)->first() : null;

        abort_if($notice === null || $notice->isDraft(), 404);

        return view('storefront.notice', ['notice' => $notice, 'text' => $notice->text()]);
    }
}
