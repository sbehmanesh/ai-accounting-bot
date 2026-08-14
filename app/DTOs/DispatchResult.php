<?php

namespace App\DTOs;

use App\Enums\DispatchType;

/**
 * The validated dispatch-classification result (Decision 1; spec: report-
 * request-extraction "Voice classified exactly like text").
 *
 * The first stage of the two-stage AI pipeline: every inbound message is
 * classified into exactly one of transaction | report | other, uniformly for
 * text and voice (the model sees the same multimodal `AIRequest`). Only
 * `transaction` proceeds to the existing analyzeTransaction path; `report`
 * routes to extractReport; `other` takes the fallback. Pure value object —
 * constructing it never touches the database.
 */
final class DispatchResult
{
    public function __construct(
        public readonly DispatchType $type,
        public readonly float $confidence = 0.0,
        public readonly ?string $rawContent = null,
    ) {}

    public function isTransaction(): bool
    {
        return $this->type === DispatchType::Transaction;
    }

    public function isReport(): bool
    {
        return $this->type === DispatchType::Report;
    }

    public function isOther(): bool
    {
        return $this->type === DispatchType::Other;
    }
}
