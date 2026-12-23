<?php

/**
 * The colour of every status the API sends (DECISION-7, owner 27 Nov). One meaning per colour:
 *   success  done, or a good result          warning  waiting for someone, or in progress
 *   danger   failed, refused or stopped      info     new, or sent
 *   neutral  not started, inactive, or ended normally
 * Every value of each status column is listed (tests/Feature/StatusColoursTest.php fails when one is missing), and
 * nothing else: ApiContract::statusMeta() builds {value, label, color} from here.
 */
return [
    'program' => [ // programs.status
        'draft' => 'neutral', 'published' => 'success', 'open' => 'success', 'under_review' => 'warning',
        'closed' => 'neutral', 'awarded' => 'success', 'completed' => 'success', 'cancelled' => 'danger',
    ],

    'program_round' => [ // program_rounds.status
        'draft' => 'neutral', 'published' => 'success', 'in_review' => 'warning', 'closed' => 'neutral', 'finalized' => 'success',
    ],

    'program_application' => [ // program_applications.status
        'draft' => 'neutral', 'pending' => 'info', 'under_review' => 'warning', 'waitlisted' => 'warning',
        'approved' => 'success', 'awarded' => 'success', 'in_monitoring' => 'warning', 'completed' => 'success',
        'rejected' => 'danger', 'withdrawn' => 'neutral',
    ],

    'program_application_round' => [ // program_applications.round_status
        'draft' => 'neutral', 'submitted' => 'info', 'assigned' => 'warning', 'under_review' => 'warning', 'scored' => 'warning',
        'advanced' => 'success', 'not_selected' => 'danger', 'ineligible' => 'danger', 'withdrawn' => 'neutral',
    ],

    'program_milestone' => [ // program_milestones.status
        'pending' => 'neutral', 'submitted' => 'info', 'under_review' => 'warning', 'audit_requested' => 'warning',
        'revision_requested' => 'warning', 'approved' => 'success', 'rejected' => 'danger', 'disbursing' => 'warning',
        'completed' => 'success', 'completion_approved' => 'success', 'completion_rejected' => 'danger',
    ],

    'milestone_fund_release' => [ // program_milestones.fund_release_status
        'locked' => 'neutral', 'approved' => 'success', 'processing' => 'warning', 'partial' => 'warning', 'released' => 'success',
    ],

    'milestone_pre_agreement' => [ // milestone_pre_agreements.status
        'pending' => 'neutral', 'submitted' => 'info', 'agreed' => 'success', 'rejected' => 'danger', 'final_rejected' => 'danger',
    ],

    'milestone_verification' => [ // milestone_verifications.decision (MPRV, mid-milestone, final approval)
        'pending' => 'warning', 'audit_requested' => 'warning', 'modification_requested' => 'warning',
        'approved' => 'success', 'rejected' => 'danger',
    ],

    'disbursement' => [ // disbursements.status
        'pending' => 'warning', 'processing' => 'warning', 'completed' => 'success', 'failed' => 'danger', 'reversed' => 'danger',
    ],

    'milestone_completion' => [ // milestone_completion_submissions.decision
        'pending' => 'warning', 'audit_requested' => 'warning', 'approved' => 'success', 'rejected' => 'danger',
    ],

    'funding_setup' => [ // program_applications.funding_setup_status
        'not_started' => 'neutral', 'in_progress' => 'warning', 'awaiting_applicant_revision' => 'warning',
        'awaiting_owner_review' => 'warning', 'revision_requested' => 'warning', 'completed' => 'success',
    ],

    'program_wallet' => [ // program_wallets.status
        'inactive' => 'neutral', 'active' => 'success', 'frozen' => 'danger', 'closed' => 'neutral',
    ],

    'knockout' => [ // program_applications.knockout_status
        'pending' => 'neutral', 'passed' => 'success', 'failed' => 'danger',
    ],

    'me_checkpoint' => [ // m_e_checkpoints.status
        'pending' => 'neutral', 'submitted' => 'info', 'changes_requested' => 'warning', 'verified' => 'success',
    ],

    'me_site_visit' => [ // m_e_site_visits.status
        'scheduled' => 'info', 'completed' => 'success', 'cancelled' => 'danger',
    ],

    'reviewer_order' => [ // reviewer_orders.work_status
        'pending' => 'neutral', 'assigned' => 'warning', 'in_progress' => 'warning', 'delivered' => 'info',
        'modification_requested' => 'warning', 'approved' => 'success', 'rejected' => 'danger',
    ],

    'reviewer_payment' => [ // reviewer_orders.payment_status
        'unpaid' => 'neutral', 'pending' => 'warning', 'leg1_processing' => 'warning', 'completed' => 'success', 'failed' => 'danger',
    ],

    // Calendar module (program expansion, Phase 4): calendar_sessions.status and calendar_session_attendees.status
    'calendar_session' => [
        'draft' => 'neutral', 'scheduled' => 'info', 'cancelled' => 'danger', 'completed' => 'success',
    ],

    'calendar_attendance' => [
        'expected' => 'neutral', 'present' => 'success', 'late' => 'warning', 'absent' => 'danger', 'excused' => 'info',
    ],

    // An investor's bid or investment in a business (My Investments): DECISION-7 rule
    'investment' => [
        'pending'            => 'info',     // bid made, waiting for the owner
        'awaiting_payment'   => 'warning',  // accepted, the remaining 75% to pay
        'under_verification' => 'warning',  // asset accepted, being verified
        'confirmed'          => 'success',
        'verified'           => 'success',
        'equipment_released' => 'success',
    ],

    // A secure file's virus scan (stored_files.status, App\Modules\SecureFiles)
    'stored_file' => [
        'pending_scan' => 'warning', 'clean' => 'success', 'infected' => 'danger', 'failed' => 'danger',
    ],

    // A cohort of a program's participants (cohorts.status, App\Modules\Cohorts, Phase 3)
    'cohort' => [
        'draft' => 'neutral', 'active' => 'success', 'completed' => 'success', 'archived' => 'neutral',
    ],

    // A message group or channel (message_groups.status, App\Modules\Groups, Phase 7)
    'message_group' => [
        'active' => 'success', 'archived' => 'neutral',
    ],

    // A file shared in a group (message_group_attachments.status, App\Modules\Groups): the virus scan's result
    'message_group_attachment' => [
        'pending_scan' => 'warning', 'clean' => 'success', 'infected' => 'danger', 'failed' => 'danger',
    ],

    // A trainer of an organization (trainers.status, App\Modules\Trainers, Phase 5)
    'trainer' => [
        'invited' => 'info', 'active' => 'success', 'inactive' => 'neutral', 'declined' => 'danger',
    ],

    // Work a trainer owes (trainer_deliverables.status)
    'trainer_deliverable' => [
        'pending' => 'neutral', 'submitted' => 'info', 'accepted' => 'success', 'returned' => 'warning',
    ],

    // A trainer's contract or fee (trainer_contracts.status)
    'trainer_contract' => [
        'draft' => 'neutral', 'active' => 'success', 'completed' => 'success', 'cancelled' => 'danger',
    ],

    // A Program Library item (library_items.status, App\Modules\Library, Phase 6)
    'library_item' => [
        'draft' => 'neutral', 'pending_approval' => 'warning', 'scheduled' => 'info', 'published' => 'success',
        'expired' => 'neutral', 'archived' => 'neutral',
    ],

    // A library item's file or link version (library_versions.status): the virus scan's result, then its approval (D-081)
    'library_version' => [
        'pending_scan' => 'warning', 'ready' => 'success', 'infected' => 'danger', 'failed' => 'danger',
        'pending_approval' => 'warning', 'rejected' => 'danger', 'returned' => 'warning', 'cancelled' => 'neutral',
    ],

    // A program survey (surveys.status, App\Modules\Surveys, Phase 8)
    'survey' => [
        'draft' => 'neutral', 'scheduled' => 'info', 'open' => 'success', 'closed' => 'neutral', 'archived' => 'neutral',
    ],

    // A person asked to answer a survey (survey_participants.status)
    'survey_participant' => [
        'pending' => 'info', 'in_progress' => 'warning', 'completed' => 'success', 'removed' => 'neutral',
    ],

    // An approval request (approval_requests.status, App\Modules\Approvals, Phase 2)
    'approval_request' => [
        'pending' => 'warning', 'returned' => 'warning', 'approved' => 'success', 'rejected' => 'danger',
        'cancelled' => 'neutral', 'voided' => 'neutral',
    ],

    // A step of an approval request (approval_request_steps.status)
    'approval_step' => [
        'waiting' => 'neutral', 'active' => 'warning', 'approved' => 'success', 'rejected' => 'danger', 'returned' => 'warning',
        'skipped' => 'neutral', 'cancelled' => 'neutral',
    ],

    // An approval template (approval_templates.status); its approved action's run (approval_requests.action_status)
    'approval_template' => ['active' => 'success', 'inactive' => 'neutral'],
    'approval_action' => ['running' => 'warning', 'done' => 'success', 'failed' => 'danger'],

    // A delegation or handover (delegations.status, App\Modules\Delegation, Phase 9)
    'delegation' => [
        'pending' => 'warning', 'active' => 'success', 'rejected' => 'danger', 'cancelled' => 'neutral', 'expired' => 'neutral',
        'reclaimed' => 'neutral', 'completed' => 'success', 'ended' => 'neutral',
    ],

    // A role of the access engine (access_roles.status, Phase 10A): an inactive custom role gives nothing
    'access_role' => ['active' => 'success', 'inactive' => 'neutral'],

    // A person's invitation to a meeting (meetings.status; old rows "active" = pending) and the host's attendance mark
    // (meetings.attendance, App\Modules\Meetings, Phase 10B)
    'meeting' => ['pending' => 'warning', 'active' => 'warning', 'accepted' => 'success', 'declined' => 'danger', 'cancelled' => 'neutral'],
    'meeting_attendance' => ['attended' => 'success', 'missed' => 'danger'],

    // Where a mentorship milestone stands (computed, App\Modules\Mentorship, Phase 10C): not chosen by the awardee,
    // planned (plan not active), waiting (an earlier milestone), sessions in progress, ready to submit the answers,
    // submitted, waiting for approval, sent back, completed
    'mentorship_progress' => [
        'not_chosen' => 'neutral', 'planned' => 'neutral', 'waiting' => 'neutral', 'in_progress' => 'warning', 'ready_to_submit' => 'info',
        'submitted' => 'warning', 'pending_approval' => 'warning', 'sent_back' => 'danger', 'completed' => 'success',
    ],
];
