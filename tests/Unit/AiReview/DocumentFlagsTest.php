<?php

use App\Service\AiReview\DocumentFlags;

it('notices a document that says it is fictional, has a placeholder email or leaves template blanks', function () {
    expect(DocumentFlags::of('This is a fictional CV for demonstration purposes. Email: jane@example.com'))->toHaveCount(2)
        ->and(DocumentFlags::of('Name: [your name here]'))->toHaveCount(1)
        ->and(DocumentFlags::of('Led a team of 12 agronomists across three counties.'))->toBe([]);
});

it('keeps identity documents from the AI by whole words, never by letters inside a name such as GreenGrid', function () {
    $x = app(\App\Service\AiReview\DocumentExtractor::class);
    foreach (['National ID', 'id-front.jpg', 'NationalID.pdf', 'passport_scan.pdf', 'passportscan.png', 'KYC form', 'Tax PIN certificate', 'taxpin.pdf', 'Proof of identity'] as $identity) {
        expect($x->isExcluded($identity))->toBeTrue("{$identity} should be kept from the AI");
    }
    foreach (['business-plan-greengrid-africa-ltd.pdf', 'GreenGrid founder CV.docx', 'Program guide', 'valid-licence.pdf', 'Business plan', 'Mid-year report'] as $ordinary) {
        expect($x->isExcluded($ordinary))->toBeFalse("{$ordinary} is an ordinary document");
    }
});
