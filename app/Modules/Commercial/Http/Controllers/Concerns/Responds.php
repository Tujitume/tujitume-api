<?php

namespace App\Modules\Commercial\Http\Controllers\Concerns;

use App\Http\Resources\ApiResponseResource;
use App\Modules\Commercial\Pricing\ProposalBlocked;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;

/** Common envelope (ApiResponseResource) with machine-readable reasons in errors.code (D-007). */
trait Responds
{
    protected function ok(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        return ApiResponseResource::success($message, $data, $status);
    }

    protected function fail(string $code, string $message, int $status = 422, array $extra = []): JsonResponse
    {
        return ApiResponseResource::error($message, ['code' => $code] + $extra, $status);
    }

    /** Domain exceptions carry a code (optionally "code:message"). */
    protected function domain(\DomainException $e, int $status = 409): JsonResponse
    {
        if ($e instanceof ProposalBlocked) {
            return $this->fail($e->getMessage(), ErrorCatalog::MESSAGES[$e->getMessage()] ?? 'This action is blocked by pricing guardrails.', 422, ['violations' => $e->violations]);
        }
        [$code, $message] = array_pad(explode(':', $e->getMessage(), 2), 2, null);

        return $this->fail($code, $message ?: (ErrorCatalog::MESSAGES[$code] ?? 'This action is not allowed now.'), ErrorCatalog::STATUS[$code] ?? $status);
    }

    protected function paginated(LengthAwarePaginator $p, callable $map): array
    {
        return ['items' => collect($p->items())->map($map)->values()->all(),
            'pagination' => ['current_page' => $p->currentPage(), 'per_page' => $p->perPage(), 'total' => $p->total(), 'last_page' => $p->lastPage()]];
    }

    protected function perPage(): int
    {
        return max(1, min(100, (int) request('per_page', 15)));
    }
}
