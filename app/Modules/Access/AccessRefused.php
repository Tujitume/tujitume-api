<?php

namespace App\Modules\Access;

use App\Http\Resources\ApiResponseResource;
use Illuminate\Http\JsonResponse;

/** A safeguard said no. Rendered as the common error envelope with a code the app can show. */
class AccessRefused extends \RuntimeException
{
    public function __construct(string $message, public string $reason = 'forbidden', public int $status = 403, public array $details = [])
    {
        parent::__construct($message);
    }

    /** errors: { code, <field>: [messages] (where a validation error puts them), other details } */
    public function render(): JsonResponse
    {
        $details = $this->details;
        $fields = (array) ($details['errors'] ?? []);
        unset($details['errors'], $fields['code']);

        return ApiResponseResource::error($this->getMessage(), ['code' => $this->reason] + $fields + $details, $this->status);
    }
}
