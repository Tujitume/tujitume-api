<?php

namespace App\Service\Account;

use Illuminate\Support\Facades\DB;

class ActionAcknowledgement
{
    // The local Terms and Privacy Policy pages both display Last Updated: 8 July 2026.
    public const TUJITUME_POLICY_VERSION = '2026-07-08';
    public const ACCOUNT_STATEMENT = 'I agree to the Tujitume Terms and acknowledge that I have read the Privacy Policy.';

    public const ACCOUNT_STATEMENT_SW = 'Nakubaliana na Masharti ya Tujitume na ninathibitisha kuwa nimesoma Sera ya Faragha.';

    public const APPLICATION_STATEMENT = 'I confirm that the information provided is accurate to the best of my knowledge and agree to the program’s application terms.';

    public const APPLICATION_STATEMENT_SW = 'Ninathibitisha kuwa taarifa nilizotoa ni sahihi kadiri ya ufahamu wangu na ninakubaliana na masharti ya maombi ya programu.';

    public const ENQUIRY_NOTICE = "We'll use your details to respond to your enquiry. See our Privacy Policy.";

    public const ENQUIRY_NOTICE_SW = 'Tutatumia taarifa zako kujibu ombi lako. Tazama Sera yetu ya Faragha.';

    public const KYC_DOCUMENT_NOTICE = "These documents help Tujitume's verification team check your identity and eligibility. They are submitted for verification and handled under our Privacy Policy.";

    public const KYC_DOCUMENT_NOTICE_SW = 'Hati hizi husaidia timu ya uthibitishaji ya Tujitume kukagua utambulisho na ustahiki wako. Zinawasilishwa kwa uthibitishaji na kushughulikiwa kwa mujibu wa Sera yetu ya Faragha.';

    public const MARKETING_STATEMENT = 'I would like to receive Tujitume news and promotional emails. I can unsubscribe at any time.';

    public const MARKETING_STATEMENT_SW = 'Ningependa kupokea habari za Tujitume na barua pepe za matangazo. Ninaweza kujiondoa wakati wowote.';

    public static function record(?int $userId, string $action, string $statement, array $policies, ?string $subjectType = null, ?int $subjectId = null): void
    {
        DB::table('action_acknowledgements')->insert([
            'user_id' => $userId,
            'action' => $action,
            'statement' => $statement,
            'policies' => json_encode($policies, JSON_THROW_ON_ERROR),
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'accepted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
