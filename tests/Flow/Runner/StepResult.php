<?php

namespace Tests\Flow\Runner;

final class StepResult
{
    public string $result = 'PASS';

    public ?string $actor = null;

    public ?string $request = null;

    public ?int $status = null;

    public ?string $responseSummary = null;

    public ?string $responseBody = null;

    public ?string $finding = null;

    public ?string $ui = null;

    public array $failures = [];

    public array $notes = [];

    public int $ms = 0;

    public function __construct(public string $id, public string $title, public string $stage)
    {
    }

    public function line(): string
    {
        $tag = match ($this->result) {
            'PASS' => 'PASS   ',
            'FAIL' => $this->finding ? 'KNOWN  ' : 'FAIL   ',
            'BLOCKED' => 'BLOCKED',
            default => 'N/A    ',
        };
        $status = $this->status !== null ? str_pad((string) $this->status, 4) : '    ';

        return sprintf('  %s %-26s %s %5dms  %s%s', $tag, $this->id, $status, $this->ms, mb_strimwidth($this->title, 0, 90, '…'),
            $this->finding && $this->result !== 'PASS' ? "  [{$this->finding}]" : '');
    }

    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
