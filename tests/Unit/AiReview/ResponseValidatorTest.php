<?php

use App\Service\AiReview\ResponseValidator;

it('accepts a valid report and normalises it', function () {
    $r = (new ResponseValidator())->validate([
        'summary' => 'ok', 'findings' => [['dimension' => 'traction', 'polarity' => 'gap', 'title' => 'T', 'body' => 'B', 'source_type' => 'answer', 'source_id' => 'A12', 'quote' => 'some quote here']],
        'scores' => [['criterion' => 'Impact', 'score' => '7', 'rationale' => 'r']],
    ], ['Impact'], true);
    expect($r['errors'])->toBe([])->and($r['data']['findings'][0]['source_id'])->toBe(12)->and($r['data']['scores'][0]['score'])->toBe(7.0);
});

it('rejects malformed output', function () {
    $v = new ResponseValidator();
    expect($v->validate(null, [], false)['errors'])->not->toBe([]);
    expect($v->validate(['summary' => '', 'findings' => 'x'], [], false)['errors'])->not->toBe([]);
    $bad = $v->validate(['summary' => 's', 'findings' => [['dimension' => 'evil', 'polarity' => 'gap', 'title' => 'T', 'body' => 'B']]], [], false);
    expect($bad['errors'])->toContain('findings[0].dimension is not allowed');
    $noQuote = $v->validate(['summary' => 's', 'findings' => [['dimension' => 'traction', 'polarity' => 'gap', 'title' => 'T', 'body' => 'B', 'source_type' => 'document', 'source_id' => 3]]], [], false);
    expect(implode(' ', $noQuote['errors']))->toContain('quote is required');
    expect($v->validate(['summary' => 's', 'findings' => []], ['Impact'], true)['errors'])->toContain('scores must be an array');
});

it('drops an extra entry that is not a criterion when every criterion is scored, and flags it when one is missing', function () {
    $v = new ResponseValidator();
    $rubric = [['name' => 'Impact', 'max' => 10], ['name' => 'Viability', 'max' => 10]];
    $scores = [['criterion' => 'Impact', 'score' => 7, 'rationale' => 'r'], ['criterion' => 'Viability', 'score' => 6, 'rationale' => 'r']];

    // "missing_items" put in the scores list by mistake (seen live): it never counts and needs no repair
    $extra = $v->validate(['summary' => 's', 'scores' => [...$scores, ['criterion' => 'missing_items', 'score' => ['Tax certificate']]]], $rubric, true);
    expect($extra['errors'])->toBe([])->and($extra['rubric_issues'])->toBe([])
        ->and(array_column($extra['data']['scores'], 'criterion'))->toBe(['Impact', 'Viability']);

    // A criterion under another name: the unknown name and the unscored criterion are both reported
    $renamed = $v->validate(['summary' => 's', 'scores' => [$scores[0], ['criterion' => 'Business viability', 'score' => 6, 'rationale' => 'r']]], $rubric, true);
    expect(implode(' ', $renamed['rubric_issues']))->toContain('"Business viability" is not one of')->toContain('no score for criterion "Viability"');
});

it('maps a criterion echoed with its description and checks each score against its range (ISSUE-35)', function () {
    $v = new \App\Service\AiReview\ResponseValidator();
    $rubric = [['name' => 'Market demand', 'max' => 100], ['name' => 'Plan clarity', 'max' => 100]];
    $out = $v->validate(['summary' => 'Fine.', 'scores' => [
        ['criterion' => 'Market demand: Is there a buyer for the produce?', 'score' => 70, 'rationale' => 'Buyers are named.'],
        ['criterion' => 'Plan clarity', 'score' => 120, 'rationale' => ''],
    ]], $rubric, true);
    expect($out['errors'])->toBe([])
        ->and($out['data']['scores'][0]['criterion'])->toBe('Market demand')
        ->and($out['data']['scores'][0]['max'])->toBe(100.0)
        ->and(implode(' ', $out['rubric_issues']))->toContain('between 0 and 100')->toContain('needs a rationale');
});
