<?php

namespace Tests\Flow\Runner;

use Symfony\Component\Yaml\Yaml;

/**
 * Loads the declarative flow spec: tests/Flow/spec/flow.yaml (index) → dataset.yaml + one YAML file per stage.
 * The spec is the single source of truth for the runner, the Pest suites, FLOW_TEST_PLAN.md and the Postman collection.
 */
final class Spec
{
    public array $index;

    public array $dataset;

    /** @var array<int, array> stages in order: ['id', 'title', 'summary', 'steps' => [...]] */
    public array $stages = [];

    public function __construct(?string $dir = null)
    {
        $dir ??= base_path('tests/Flow/spec');
        $this->index = Yaml::parseFile($dir.'/flow.yaml');
        $this->dataset = Yaml::parseFile($dir.'/'.($this->index['dataset'] ?? 'dataset.yaml'));
        foreach ((array) ($this->index['stages'] ?? []) as $file) {
            $stage = Yaml::parseFile($dir.'/'.$file);
            $stage['file'] = $file;
            $stage['steps'] = array_values((array) ($stage['steps'] ?? []));
            foreach ($stage['steps'] as $step) {
                // a `steps:` block only runs inside a loop; without `each:` it would pass without running anything
                if (isset($step['steps']) && ! isset($step['each'])) {
                    throw new \InvalidArgumentException("{$file}: step ".($step['id'] ?? '?').' has steps: but no each:. Use separate steps.');
                }
            }
            $this->stages[] = $stage;
        }
    }

    public static function load(?string $dir = null): self
    {
        return new self($dir);
    }

    public function stageIds(): array
    {
        return array_map(fn ($s) => $s['stage'], $this->stages);
    }

    public function stage(string $id): ?array
    {
        foreach ($this->stages as $s) {
            if (strcasecmp($s['stage'], $id) === 0) {
                return $s;
            }
        }

        return null;
    }

    /** Position of a stage id in the run order (S1 → 1). */
    public function position(string $id): int
    {
        foreach ($this->stages as $i => $s) {
            if (strcasecmp($s['stage'], $id) === 0) {
                return $i;
            }
        }
        throw new \InvalidArgumentException("Unknown stage {$id}. Stages: ".implode(', ', $this->stageIds()));
    }

    /** Every step, flattened (for the plan and Postman generators). */
    public function allSteps(): array
    {
        $out = [];
        foreach ($this->stages as $stage) {
            foreach ($stage['steps'] as $step) {
                $out[] = ['stage' => $stage['stage']] + $step;
            }
        }

        return $out;
    }
}
