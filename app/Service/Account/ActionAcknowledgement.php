<?php

namespace App\Service\Account;

use Illuminate\Support\Facades\DB;

class ActionAcknowledgement
{
    // The "last updated" day of each Tujitume policy page (tujitume-frontend src/pages/legal/legalDocument.js)
    public const TUJITUME_POLICY_VERSION = '2026-07-08'; // Terms of Use

    public const PRIVACY_POLICY_VERSION = '2026-12-10';

    public const ACCEPTABLE_USE_VERSION = '2026-07-08';

    // Word for word what the frontend shows (common.json legalConsent.*; the application one adds legalConsent.program)
    public const ACCOUNT_STATEMENT = 'I agree to the Terms of Use and the Acceptable Use Policy, and I have read the Privacy Policy, including how AI features use my information.';

    public const ACCOUNT_STATEMENT_SW = 'Nakubali Masharti ya Matumizi na Sera ya Matumizi Yanayokubalika, na nimesoma Sera ya Faragha, ikiwemo jinsi vipengele vya AI vinavyotumia taarifa zangu.';

    public const APPLICATION_STATEMENT = 'I confirm that the information provided is accurate to the best of my knowledge and agree to the program’s application terms. I have read the Tujitume Privacy Policy, including how AI-assisted review works.';

    public const APPLICATION_STATEMENT_SW = 'Ninathibitisha kuwa taarifa nilizotoa ni sahihi kadiri ya ufahamu wangu na ninakubaliana na masharti ya maombi ya programu. Nimesoma Sera ya Faragha ya Tujitume, ikiwemo jinsi ukaguzi unaosaidiwa na AI unavyofanya kazi.';

    public const ENQUIRY_NOTICE = "We'll use your details to respond to your enquiry. See our Privacy Policy.";

    public const ENQUIRY_NOTICE_SW = 'Tutatumia taarifa zako kujibu ombi lako. Tazama Sera yetu ya Faragha.';

    public const KYC_DOCUMENT_NOTICE = "These documents help Tujitume's verification team check your identity and eligibility. They are submitted for verification and handled under our Privacy Policy.";

    public const KYC_DOCUMENT_NOTICE_SW = 'Hati hizi husaidia timu ya uthibitishaji ya Tujitume kukagua utambulisho na ustahiki wako. Zinawasilishwa kwa uthibitishaji na kushughulikiwa kwa mujibu wa Sera yetu ya Faragha.';

    public const MARKETING_STATEMENT = 'I would like to receive Tujitume news and promotional emails. I can unsubscribe at any time.';

    public const MARKETING_STATEMENT_SW = 'Ningependa kupokea habari za Tujitume na barua pepe za matangazo. Ninaweza kujiondoa wakati wowote.';

    /** The policies an account agrees to at sign-up or when it accepts an invitation */
    public static function accountPolicies(): array
    {
        return [
            'terms' => ['url' => 'https://tujitume.com/terms', 'version' => self::TUJITUME_POLICY_VERSION],
            'acceptable_use' => ['url' => 'https://tujitume.com/acceptable-use', 'version' => self::ACCEPTABLE_USE_VERSION],
            'privacy' => ['url' => 'https://tujitume.com/privacy-policy', 'version' => self::PRIVACY_POLICY_VERSION],
        ];
    }

    /** Tujitume's own Privacy Policy as a policy entry */
    public static function privacyPolicy(): array
    {
        return ['type' => 'privacy_policy', 'url' => 'https://tujitume.com/privacy-policy', 'version' => self::PRIVACY_POLICY_VERSION];
    }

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
