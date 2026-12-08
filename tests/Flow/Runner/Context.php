<?php

namespace Tests\Flow\Runner;

/** Everything a running flow shares: dataset, actors, HTTP client, fixture files, options. */
final class Context
{
    public string $runId;

    public HttpClient $http;

    public Actors $actors;

    public Files $files;

    public array $dataset = [];

    /** Options: variant, strict, fail_fast, verbose, stages filter… */
    public array $options = [];

    /** Mail recorder index at the start of the current step (mail assertions look at what the step sent). */
    public int $mailMark = 0;

    public int $liprMark = 0;

    /** @var callable|null fn(string $line) for live output */
    public $out = null;

    public function __construct(array $dataset, array $options = [])
    {
        $this->runId = $options['run_id'] ?? date('Ymd-His'); // real time: the flow clock is in 2027
        $this->dataset = $dataset;
        $this->options = $options;
        $this->http = new HttpClient();
        $this->files = new Files();
        $this->actors = new Actors($this);
    }

    public function say(string $line): void
    {
        if ($this->out) {
            ($this->out)($line);
        }
    }
}
