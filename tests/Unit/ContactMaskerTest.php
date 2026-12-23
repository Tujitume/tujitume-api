<?php

namespace Tests\Unit;

use App\Service\Validation\ContactMasker;
use PHPUnit\Framework\TestCase;

/** The one rule that hides phone numbers and emails in one-to-one and group messages */
class ContactMaskerTest extends TestCase
{
    public function test_it_hides_phone_numbers_and_emails_and_keeps_the_rest(): void
    {
        $this->assertSame('Call *** or ***', ContactMasker::mask('Call +254 712 345 678 or jane.doe@example.co.ke'));
        $this->assertSame('Ring (*** now', ContactMasker::mask('Ring (0712) 345-678 now')); // the one-to-one rule as it always was: the number goes, a leading bracket stays
        $this->assertSame('Room 12, 2026 budget, see https://example.org/plan', ContactMasker::mask('Room 12, 2026 budget, see https://example.org/plan'));
        $this->assertSame('', ContactMasker::mask(''));
    }
}
