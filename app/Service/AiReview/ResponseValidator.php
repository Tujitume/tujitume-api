<?php

namespace App\Service\AiReview;

use App\Models\Programs\Ai\ApplicationAiFinding;

/** Strict validation of model output. Returns errors, never throws. */
class ResponseValidator
{
    /** @return array{errors:array<int,string>, rubric_issues:array<int,string>, data:array} */
    public function validate(?array $json, array $criteriaNames, bool $requireScores): array
    {
        $errors = [];
        if (! is_array($json)) return ['errors' => ['reply is not a JSON object'], 'rubric_issues' => [], 'data' => []];

        $summary = $json['summary'] ?? null;
        if (! is_string($summary) || trim($summary) === '') $errors[] = 'summary must be a non-empty string';

        $findings = [];
        // Findings are no longer asked for (the reviewer reads the score and the reason for each criterion), so none is fine; any sent are still checked
        if (isset($json['findings']) && ! is_array($json['findings'])) {
            $errors[] = 'findings must be an array';
        } elseif (isset($json['findings'])) {
            foreach ($json['findings'] as $i => $f) {
                if (! is_array($f)) { $errors[] = "findings[{$i}] must be an object"; continue; }
                $e = [];
                if (! in_array($f['dimension'] ?? null, [...ApplicationAiFinding::DIMENSIONS, 'data_quality'], true)) $e[] = "findings[{$i}].dimension is not allowed";
                if (! in_array($f['polarity'] ?? null, ApplicationAiFinding::POLARITIES, true)) $e[] = "findings[{$i}].polarity is not allowed";
                if (! is_string($f['title'] ?? null) || trim($f['title']) === '') $e[] = "findings[{$i}].title is required";
                if (! is_string($f['body'] ?? null) || trim($f['body']) === '') $e[] = "findings[{$i}].body is required";
                $type = $f['source_type'] ?? null;
                if ($type !== null && ! in_array($type, ['answer', 'document', 'program', 'custom_field'], true)) $e[] = "findings[{$i}].source_type is not allowed";
                if (in_array($type, ['answer', 'document'], true)) {
                    if (! isset($f['source_id'])) $e[] = "findings[{$i}].source_id is required when a source is cited";
                    if (! is_string($f['quote'] ?? null) || trim($f['quote']) === '') $e[] = "findings[{$i}].quote is required when a source is cited";
                }
                if (isset($f['confidence']) && ! in_array($f['confidence'], ['low', 'medium', 'high'], true)) $e[] = "findings[{$i}].confidence is not allowed";
                if ($e) { $errors = array_merge($errors, $e); continue; }

                $findings[] = [
                    'dimension' => $f['dimension'], 'polarity' => $f['polarity'],
                    'title' => mb_substr(trim($f['title']), 0, 200), 'body' => trim($f['body']),
                    'confidence' => $f['confidence'] ?? null, 'source_type' => $type,
                    'source_id' => isset($f['source_id']) ? (int) preg_replace('/\D/', '', (string) $f['source_id']) : null,
                    'page' => isset($f['page']) && is_numeric($f['page']) ? (int) $f['page'] : null,
                    'quote' => isset($f['quote']) ? mb_substr(trim((string) $f['quote']), 0, 300) : null,
                ];
            }
        }

        $scores = [];
        // Rubric problems (a name that is not a criterion, a score outside its range, no rationale, a criterion left out):
        // the analyzer asks once more; if they stay, the scores are capped / zero-filled and the review needs attention
        $rubricIssues = [];
        // The rubric: [{name, max}] (or plain names, without a range check)
        $rubric = collect($criteriaNames)->map(fn ($c) => is_array($c) ? ['name' => trim((string) ($c['name'] ?? '')), 'max' => isset($c['max']) ? (float) $c['max'] : null] : ['name' => trim((string) $c), 'max' => null])
            ->filter(fn ($c) => $c['name'] !== '')->values();
        if ($requireScores) {
            if (! isset($json['scores']) || ! is_array($json['scores'])) {
                $errors[] = 'scores must be an array';
            } else {
                $seen = [];
                $unknown = [];
                foreach ($this->scoreList($json['scores']) as $i => $s) {
                    $given = is_array($s) && is_string($s['criterion'] ?? null) ? trim($s['criterion']) : null;
                    $criterion = $given === null ? null : ($rubric->isEmpty() ? ['name' => $given, 'max' => null] : $this->matchCriterion($given, $rubric));
                    if ($given !== null && ! $criterion) {
                        // Not a criterion of this round (for example "missing_items" put in the wrong list): it never counts
                        $unknown[] = "scores[{$i}].criterion \"{$given}\" is not one of: ".$rubric->pluck('name')->map(fn ($n) => '"'.$n.'"')->implode(', ');
                        continue;
                    }
                    if (! $criterion || ! is_numeric($s['score'] ?? null)) {
                        $errors[] = "scores[{$i}] needs criterion and numeric score";
                        continue;
                    }
                    $score = (float) $s['score'];
                    $max = $criterion['max'] ?? (isset($s['max']) && is_numeric($s['max']) ? (float) $s['max'] : null);
                    if ($score < 0 || ($max !== null && $score > $max)) {
                        // kept, and capped to the range when it is mapped (an injected 100 can never count for more)
                        $rubricIssues[] = "scores[{$i}] for \"{$criterion['name']}\" must be between 0 and ".($max ?? 'its max').", got {$score}";
                    }
                    $rationale = trim((string) ($s['rationale'] ?? ''));
                    if ($rationale === '') {
                        $rubricIssues[] = "scores[{$i}] for \"{$criterion['name']}\" needs a rationale";
                    }
                    $seen[$criterion['name']] = true;
                    $scores[] = ['criterion' => $criterion['name'], 'score' => $score, 'max' => $max, 'rationale' => $rationale];
                }
                $unscored = $rubric->filter(fn ($c) => ! isset($seen[$c['name']]));
                // An extra entry is only a problem when a criterion went unscored: then it may be that criterion under another name
                if ($unscored->isNotEmpty()) $rubricIssues = array_merge($rubricIssues, $unknown);
                foreach ($unscored as $c) {
                    $rubricIssues[] = "no score for criterion \"{$c['name']}\" (score 0 to ".($c['max'] ?? 'max').')';
                }
            }
        } elseif (isset($json['scores']) && is_array($json['scores'])) {
            foreach ($this->scoreList($json['scores']) as $s) {
                if (is_array($s) && is_string($s['criterion'] ?? null) && is_numeric($s['score'] ?? null)) {
                    $scores[] = ['criterion' => trim($s['criterion']), 'score' => (float) $s['score'], 'max' => isset($s['max']) && is_numeric($s['max']) ? (float) $s['max'] : null, 'rationale' => trim((string) ($s['rationale'] ?? ''))];
                }
            }
        }

        $missing = array_values(array_filter(array_map(fn ($m) => is_string($m) ? mb_substr(trim($m), 0, 300) : null, (array) ($json['missing_items'] ?? []))));

        return ['errors' => $errors, 'rubric_issues' => $rubricIssues, 'data' => ['summary' => is_string($summary) ? trim($summary) : '', 'findings' => $findings, 'scores' => $scores, 'missing_items' => $missing]];
    }

    /**
     * The scores as entries of {criterion, score, max, rationale}, also when a reply keyed them by criterion
     * ({"business_viability": {"score": 7, ...}} or {"business_viability": 7}) or put the rationale under another name.
     */
    private function scoreList(array $scores): array
    {
        $out = [];
        foreach ($scores as $key => $s) {
            if (is_string($key) && ! is_array($s)) {
                $s = ['criterion' => $key, 'score' => $s];
            } elseif (is_string($key) && ! isset($s['criterion'])) {
                $s['criterion'] = $key;
            }
            if (is_array($s) && trim((string) (is_string($s['rationale'] ?? null) ? $s['rationale'] : '')) === '') {
                foreach (['reason', 'reasoning', 'justification', 'explanation', 'comment', 'comments', 'notes'] as $other) {
                    if (is_string($s[$other] ?? null) && trim($s[$other]) !== '') {
                        $s['rationale'] = $s[$other];
                        break;
                    }
                }
            }
            $out[$key] = $s;
        }

        return $out;
    }

    /**
     * The rubric criterion a reply names: the exact name (any case), or the name echoed with its description
     * ("Market demand: Is there a buyer?", "Market demand - …"), never a loose guess.
     */
    private function matchCriterion(string $given, $rubric): ?array
    {
        // "business_viability" is "Business viability" written as a key
        $norm = fn ($v) => mb_strtolower(trim((string) preg_replace('/[_\s]+/', ' ', trim(trim($v), '"\''))));
        $g = $norm($given);
        foreach ($rubric as $c) {
            if ($norm($c['name']) === $g) return $c;
        }
        foreach ($rubric as $c) {
            $n = $norm($c['name']);
            foreach ([':', ' - ', ' — ', ' (', '.'] as $sep) {
                if (str_starts_with($g, $n.$sep) || str_starts_with($g, $n.trim($sep))) return $c;
            }
        }

        return null;
    }
}
