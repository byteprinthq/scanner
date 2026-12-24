<?php

declare(strict_types=1);

namespace Scanner;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** An answer people understand, in their language. */
final class Refused extends RuntimeException
{
    /** @param array<string, string|int> $names */
    public function __construct(public readonly string $why, private readonly int $status = 422, array $names = [], private readonly ?string $field = null)
    {
        parent::__construct((string) trans("ext-scanner::ui.no.$why", $names));
    }

    public function render(): JsonResponse
    {
        return new JsonResponse(['message' => $this->getMessage(), 'errors' => [['code' => 'scanner', 'why' => $this->why, 'status' => (string) $this->status, 'detail' => $this->getMessage()] + ($this->field === null ? [] : ['meta' => ['source_field' => $this->field]])]], $this->status);
    }

    /** Expected, so not for the log of the panel. */
    public function report(): bool
    {
        return true;
    }
}
