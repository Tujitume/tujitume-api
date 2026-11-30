<?php

namespace App\Modules\Commercial\Pricing;

/** A proposal action refused by guardrails; carries the violations for errors.violations. */
class ProposalBlocked extends \DomainException
{
    public function __construct(string $code, public readonly array $violations)
    {
        parent::__construct($code);
    }
}
