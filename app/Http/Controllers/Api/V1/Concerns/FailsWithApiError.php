<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Support\ApiResponse;
use Illuminate\Http\Exceptions\HttpResponseException;

trait FailsWithApiError
{
    protected function fail(string $code, string $message, int $status = 422): never
    {
        throw new HttpResponseException(ApiResponse::error($code, $message, $status));
    }
}