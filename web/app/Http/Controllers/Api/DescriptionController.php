<?php

namespace App\Http\Controllers\Api;

use App\Api\Spec\OpenApi;
use Illuminate\Http\JsonResponse;

/**
 * `/api/v1/openapi.json` (P74): the API described for programs. Public, and readable from other websites, so that anybody's
 * viewer can show it.
 */
class DescriptionController
{
    public function __invoke(): JsonResponse
    {
        return new JsonResponse(OpenApi::document(), 200, ['Access-Control-Allow-Origin' => '*'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
}
