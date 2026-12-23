# Route permissions: every organization route

Status: proposal for Gate 1. Companion to [PERMISSION_MATRIX.md](PERMISSION_MATRIX.md).

The table was generated from the live route list (all 400 routes the program organization uses). The "role check
today" column comes from the real `OrganizationPermission::abilityFor`, run against each route. The "record check
today" column comes from reading each controller method and the helpers it calls, corrected by hand where the check
sits in a service.

How to read it:

- **Permission**: what the route will need under the new engine.
- **Others who may call it**: people who pass without a staff permission, by their own right: the applicant on their
  own application, the assigned person (coach, inspector, auditor), or the supplier.
- **Role check today**:
  - "all roles": owner, Super Admin, Editor, Viewer and Business Coach.
  - "Editor and up": owner, Super Admin and Editor.
  - "Editor, Business Coach": owner, Super Admin, Editor and Business Coach.
  - "Super Admin": owner and Super Admin.
  - "none": no role check on this route.
- **Record check today**:
  - "program team": `ProgramAccess::owns`, meaning owner, Super Admin, Editor or Viewer of the program's
    organization. Business Coaches are left out.
  - "same organization": anyone on the organization's team, whatever their role, so internal Business Coaches pass
    too (Q-14 limits them in Phase 1). Until the security batch (2026-12-22), the `ProgramAccess` helpers
    (`authorizeApplication`, `authorizeRound`, `authorizeMilestone`, `authorizeProgramOwner`, `authorizeProgramStaff`)
    and the organization wallet also let in external Business Coaches, who are linked to the organization without being
    on the team (finding S-25, fixed: now they pass only where their rounds give them access).
  - "program creator only": only the person who created the program.
  - "owner or Super Admin" and "own records" mean what they say.
  - "or the assigned person": the coach, inspector or auditor the work was given to may also pass. "Only the
    assigned person": nobody else passes.
  - "no record check": nothing beyond the role check.

## Staff routes (need a permission)

### Programs (`programs`): 21 routes

| Route | Permission | Others who may call it | Role check today | Record check today | Note |
|---|---|---|---|---|---|
| `GET home/programs` | `programs.view` | anyone: the public list of published programs | none | same organization | an organization member gets their organization's programs |
| `GET program/get_program/{id}` | `programs.view` | anyone, signed in or not, if the program is listed | none | program team; others only see a listed program |  |
| `GET programs/get_program/{id}` | `programs.view` | any signed-in user, if the program is listed | all roles | program team; others only see a listed program |  |
| `GET programs/programs` | `programs.view` |  | all roles | same organization |  |
| `GET programs/{program}/email-templates` | `programs.view` |  | all roles | program creator only |  |
| `GET programs/{program}/email-templates/defaults` | `programs.view` |  | all roles | program creator only |  |
| `GET programs/{program}/email-templates/{event}` | `programs.view` |  | all roles | program creator only |  |
| `GET programs/{program}/overview/activity` | `programs.view` |  | all roles | same organization |  |
| `POST programs/create-program` | `programs.create` |  | Editor and up | no record check |  |
| `POST programs/programs/{program}/duplicate` | `programs.duplicate` |  | Editor and up | program team | was `programs.create` until Phase 10A |
| `POST programs/{program}/duplicate` | `programs.duplicate` |  | Editor and up | program team | was `programs.create` until Phase 10A |
| `POST programs/programs/{program}` | `programs.edit` |  | Editor and up | program team |  |
| `POST programs/programs/{program}/cover` | `programs.edit` |  | Editor and up | program team |  |
| `POST programs/programs/{program}/cover/remove` | `programs.edit` |  | Editor and up | program team |  |
| `POST programs/programs/{program}/intro-video` | `programs.edit` |  | Editor and up | program team |  |
| `POST programs/programs/{program}/intro-video/remove` | `programs.edit` |  | Editor and up | program team |  |
| `PATCH programs/{program}/email-templates/language` | `programs.configure` |  | Editor and up | program creator only | was `programs.edit` until Phase 10A |
| `DELETE programs/{program}/email-templates/{event}` | `programs.configure` |  | Super Admin | program creator only | reset a template to the default; today needs delete; was `programs.edit` until Phase 10A |
| `PATCH programs/{program}/email-templates/{event}` | `programs.configure` |  | Editor and up | program creator only | was `programs.edit` until Phase 10A |
| `DELETE programs/delete-program/{id}` | `programs.delete` |  | Super Admin | program team |  |
| `GET programs/visibility/{program_id}` | `programs.publish` |  | Editor and up | program team | a GET that changes data |

### Rounds and activities (`rounds`): 19 routes

| Route | Permission | Others who may call it | Role check today | Record check today | Note |
|---|---|---|---|---|---|
| `GET programs/rounds/{round}` | `rounds.view` | assigned person too | all roles | program team |  |
| `GET programs/rounds/{round}/questions` | `rounds.view` |  | Editor and up | program team | today needs edit: its path is in EDITING_DELETES (quirk Q-L1) |
| `GET programs/{program}/rounds` | `rounds.view` | assigned person too | all roles | same organization, or the assigned person |  |
| `POST programs/{program}/rounds` | `rounds.create` |  | Editor and up | program team |  |
| `POST programs/questions/import/google-form` | `rounds.configure` |  | Editor and up | no record check | was `rounds.edit` until Phase 10A |
| `DELETE programs/questions/{question}` | `rounds.edit` |  | Editor and up | program team |  |
| `PATCH programs/questions/{question}` | `rounds.edit` |  | Editor and up | program team |  |
| `PATCH programs/rounds/{round}` | `rounds.edit` |  | Editor and up | program team |  |
| `POST programs/rounds/{round}/configuration-steps` | `rounds.configure` |  | Editor and up | program team | was `rounds.edit` until Phase 10A |
| `DELETE programs/rounds/{round}/questions` | `rounds.edit` |  | Editor and up | program team |  |
| `POST programs/rounds/{round}/questions` | `rounds.edit` |  | Editor and up | program team |  |
| `DELETE programs/rounds/{round}/questions/{question}` | `rounds.edit` |  | Super Admin | program team | today needs delete on this address only (quirk Q-L2) |
| `PATCH programs/rounds/{round}/questions/{question}` | `rounds.edit` |  | Editor and up | program team |  |
| `PUT programs/rounds/{round}/questions/{question}` | `rounds.edit` |  | Editor and up | program team |  |
| `PATCH programs/{program}/rounds/{round}` | `rounds.edit` |  | Editor and up | program team |  |
| `PUT programs/{program}/rounds/{round}` | `rounds.edit` |  | Editor and up | program team |  |
| `DELETE programs/rounds/{round}` | `rounds.delete` |  | Super Admin | program team |  |
| `DELETE programs/{program}/rounds/{round}` | `rounds.delete` |  | Super Admin | program team |  |
| `POST programs/rounds/{round}/publish` | `rounds.publish` |  | Editor and up | program creator only |  |

### Applications and selection (`applications`): 29 routes

| Route | Permission | Others who may call it | Role check today | Record check today | Note |
|---|---|---|---|---|---|
| `GET programs/applications-overview` | `applications.view` |  | all roles | same organization |  |
| `GET programs/applications/{application_id}/rounds/{round_id}/answers` | `applications.view` | applicant, assigned person too | all roles | program team |  |
| `GET programs/applications/{application_id}/rounds/{round_id}/documents` | `applications.view` | applicant, assigned person too | all roles | program team |  |
| `GET programs/applications/{application}/answers/{answer}/file` | `applications.view` | applicant, assigned person too | all roles | program team, or the assigned person |  |
| `GET programs/applications/{application}/documents/{document}/file` | `applications.view` | applicant, assigned person too | all roles | program team, or the assigned person |  |
| `GET programs/applications/{application}/rounds-history` | `applications.view` | applicant, assigned person too | all roles | same organization, or the assigned person |  |
| `GET programs/applications/{id}` | `applications.view` | applicant, assigned person too | all roles | same organization, or the assigned person |  |
| `GET programs/get-watchlist` | `applications.view` |  | all roles | own records |  |
| `GET programs/rounds/applications/{application}` | `applications.view` | applicant, assigned person too | all roles | same organization, or the assigned person |  |
| `GET programs/rounds/{round}/applications` | `applications.view` | assigned person too | all roles | same organization, or the assigned person |  |
| `GET programs/rounds/{round}/applications/active` | `applications.view` |  | all roles | program team |  |
| `GET programs/rounds/{round}/applications/advanced` | `applications.view` |  | all roles | program team |  |
| `GET programs/rounds/{round}/applications/not_selected` | `applications.view` |  | all roles | program team |  |
| `GET programs/rounds/{round}/applications/score-line` | `applications.view` | assigned person too | all roles | same organization, or the assigned person |  |
| `GET programs/rounds/{round}/applications/{application}` | `applications.view` | applicant, assigned person too | all roles | same organization, or the assigned person, or the applicant |  |
| `GET programs/rounds/{round}/finalize-preview` | `applications.view` |  | all roles | program team |  |
| `GET programs/rounds/{round}/rounds-history` | `applications.view` | applicant, assigned person too | all roles | same organization, or the assigned person |  |
| `GET programs/{program_id}/applications` | `applications.view` | assigned person too | all roles | same organization, or the assigned person |  |
| `GET programs/{program}/overview/applications` | `applications.view` |  | all roles | same organization |  |
| `GET programs/{program}/round-applications` | `applications.view` | assigned person too | all roles | same organization, or the assigned person |  |
| `GET programs/store-watchlist/{pitch_id}` | `applications.edit` |  | Editor and up | program team, own records | bookmark; only applications of your organization's programs (finding S-07, fixed) |
| `POST programs/applications/{application}/advance` | `applications.approve` |  | Editor and up | program team |  |
| `POST programs/applications/{application}/award` | `applications.approve` |  | Editor and up | program creator only | also sets money aside in the program wallet |
| `POST programs/applications/{pitch}/accept` | `applications.approve` |  | Editor and up | program creator only |  |
| `PATCH programs/documents/{document_id}/verify` | `applications.approve` |  | Editor and up | program team |  |
| `POST programs/rounds/{round}/applications/decide` | `applications.approve` |  | Editor and up | program team | a "reject" decision needs applications.reject |
| `POST programs/rounds/{round}/finalize` | `applications.approve` |  | Editor and up | program team | also records who is not selected; the final round also starts coach payments |
| `POST programs/applications/{application}/reject` | `applications.reject` |  | Editor and up | program team |  |
| `PATCH programs/documents/{document_id}/reject` | `applications.reject` |  | Editor and up | program team |  |

### Reviews (Business Coaches, scoring, AI review) (`reviews`): 28 routes

| Route | Permission | Others who may call it | Role check today | Record check today | Note |
|---|---|---|---|---|---|
| `GET organizations/external-reviewers` | `reviews.view` |  | all roles | same organization | lists every external reviewer on the platform with email and phone (finding S-11) |
| `GET programs/applications/{application}/ai-review` | `reviews.view` | assigned person too | all roles | program team, or the assigned person |  |
| `GET programs/applications/{application}/ai-usage` | `reviews.view` |  | all roles | program team, or the assigned person |  |
| `GET programs/owner/reviewer-orders` | `reviews.view` |  | all roles | program team |  |
| `GET programs/reviewer-orders/{order}/payment-status` | `reviews.view` | assigned person too | all roles | program creator only, or the assigned person |  |
| `GET programs/rounds/{round}/ai-reviews` | `reviews.view` |  | all roles | program team |  |
| `GET programs/rounds/{round}/ai-reviews/activity` | `reviews.view` |  | all roles | program team |  |
| `GET programs/rounds/{round}/ai-reviews/items` | `reviews.view` |  | all roles | program team |  |
| `GET programs/rounds/{round}/reviewer-orders` | `reviews.view` |  | all roles | program team |  |
| `GET programs/rounds/{round}/reviewers` | `reviews.view` |  | all roles | program team |  |
| `POST programs/applications/{application}/ai-review/rerun` | `reviews.edit` |  | Editor and up | program team | spends AI credits |
| `POST programs/documents/{document_id}/ai-check` | `reviews.edit` |  | Editor and up | program team |  |
| `POST programs/rounds/{round}/ai-reviews/rerun-attention` | `reviews.edit` |  | Editor and up | program team | spends AI credits |
| `POST programs/rounds/{round}/ai-reviews/resume` | `reviews.edit` |  | Editor and up | program team | spends AI credits |
| `POST programs/rounds/{round}/ai-reviews/stop` | `reviews.edit` |  | Editor and up | program team | spends AI credits |
| `DELETE programs/rounds/{round}/reviewers/{reviewer}` | `reviews.delete` |  | Super Admin | program team | removes only the chosen coach; it used to remove every coach of the round (finding S-04, fixed) |
| `POST programs/reviewer-orders/{order}/approve` | `reviews.approve` |  | Editor and up | program team |  |
| `POST programs/reviewer-orders/{order}/reject` | `reviews.reject` |  | Editor and up | program team |  |
| `POST programs/reviewer-orders/{order}/request-modification` | `reviews.reject` |  | Editor and up | program team |  |
| `DELETE programs/rounds/{round}/applications/{application}/assignment` | `reviews.assign` |  | Editor and up | program team |  |
| `POST programs/rounds/{round}/reviewers` | `reviews.assign` |  | Editor and up | program team | no same-organization check on the coach (finding S-12) |
| `POST programs/rounds/{round}/reviewers/{reviewer}/assign-applications` | `reviews.assign` |  | Editor and up | program team |  |
| `POST programs/imports/{import}/invite-coaches` | `reviews.invite` |  | Editor and up | same organization |  |
| `POST register/external-reviewer` | `reviews.invite` |  | none | owner or Super Admin |  |
| `PATCH programs/ai-findings/{finding}` | `reviews.score` | assigned person too | Editor, Business Coach | program team, or the assigned person |  |
| `POST programs/applications/{application}/ai-review/findings` | `reviews.score` | assigned person too | Editor, Business Coach | program team, or the assigned person |  |
| `POST programs/applications/{application}/scores` | `reviews.score` | assigned person too | Editor, Business Coach | program creator only, or the assigned person |  |
| `POST programs/rounds/{round}/applications/{application}/start-review` | `reviews.score` | assigned person too | Editor, Business Coach | only the assigned person |  |

### Cohort Management (today: Program Dealroom) (`cohorts`): 5 routes

| Route | Permission | Others who may call it | Role check today | Record check today | Note |
|---|---|---|---|---|---|
| `GET programs/dealroom/applications/{application}` | `cohorts.view` | applicant, assigned person too | all roles | same organization, or the assigned person |  |
| `GET programs/milestones/{milestone}/deal-room` | `cohorts.view` | applicant, supplier too | all roles | program creator only |  |
| `GET programs/owner/awarded-applications` | `cohorts.view` |  | all roles | program team |  |
| `GET programs/{program_id}/applications/awarded` | `cohorts.view` |  | all roles | program team |  |
| `POST programs/milestones/{milestone}/deal-room` | `cohorts.edit` | applicant, supplier too | Editor and up | program creator only |  |

### Funding (`funding`): 49 routes

| Route | Permission | Others who may call it | Role check today | Record check today | Note |
|---|---|---|---|---|---|
| `POST lipr/disbursement-status` | `funding.view` |  | none | no record check | status only; no record check |
| `GET programs/applications/{application_id}/milestones/revision-feedback` | `funding.view` | applicant too | all roles | program team |  |
| `GET programs/applications/{application_id}/milestones/templates` | `funding.view` | applicant too | all roles | program team |  |
| `GET programs/milestones/{milestone}/agreements` | `funding.view` | applicant too | all roles | program creator only |  |
| `GET programs/milestones/{milestone}/budget-items` | `funding.view` | applicant, assigned person too | all roles | same organization, or the assigned person |  |
| `GET programs/milestones/{milestone}/completions` | `funding.view` | applicant too | all roles | program creator only |  |
| `GET programs/milestones/{milestone}/disbursement-data` | `funding.view` | applicant, assigned person too | all roles | same organization, or the assigned person |  |
| `GET programs/milestones/{milestone}/suppliers` | `funding.view` | applicant, assigned person too | all roles | same organization, or the assigned person |  |
| `GET programs/milestones/{milestone}/suppliers/{supplier}` | `funding.view` | applicant, assigned person too | all roles | same organization, or the assigned person |  |
| `GET programs/milestones/{milestone}/verifications` | `funding.view` | applicant, assigned person too | all roles | same organization, or the assigned person |  |
| `GET programs/{program}/overview/wallet` | `funding.view` |  | all roles | same organization |  |
| `GET programs/{program}/wallets` | `funding.view` |  | all roles | same organization |  |
| `POST programs/applications/{application_id}/milestones/submit-plan` | `funding.edit` | applicant too | Editor and up | program team |  |
| `POST programs/applications/{application_id}/milestones/templates` | `funding.edit` |  | Editor and up | program team |  |
| `POST programs/applications/{application}/planning-mode` | `funding.configure` |  | Editor and up | program team | was `funding.edit` until Phase 10A |
| `PATCH programs/milestones/templates/{milestone_id}` | `funding.edit` | applicant too | Editor and up | program creator only, or the applicant |  |
| `POST programs/milestones/{milestone}/agreements/{type}/comment` | `funding.edit` | applicant too | Editor and up | program team | marking as read needs edit today |
| `POST programs/milestones/{milestone}/agreements/{type}/read` | `funding.edit` | applicant too | Editor and up | program team | marking as read needs edit today |
| `POST programs/milestones/{milestone}/agreements/{type}/reopen` | `funding.edit` |  | Editor and up | program team |  |
| `POST programs/milestones/{milestone}/assign-suppliers` | `funding.edit` | applicant too | Editor and up | program team | accepts a supplier from any directory (finding S-13) |
| `POST programs/milestones/{milestone}/budget-items` | `funding.edit` | applicant too | Editor and up | program team |  |
| `POST programs/milestones/{milestone}/suppliers` | `funding.edit` | applicant too | Editor and up | no record check | accepts a supplier from any directory (finding S-13) |
| `PATCH programs/verifications/{verification}/cancel-audit` | `funding.edit` |  | Editor and up | program team | cancel refunds a held fee |
| `PATCH programs/verifications/{verification}/skip-audit` | `funding.edit` |  | Editor and up | program team | cancel refunds a held fee |
| `DELETE programs/milestones/templates/{milestone_id}` | `funding.delete` |  | Super Admin | program team |  |
| `DELETE programs/milestones/{milestone}/budget-items/{budgetItemId}` | `funding.delete` | applicant too | Super Admin | program creator only |  |
| `DELETE programs/milestones/{milestone}/suppliers/{supplier}` | `funding.delete` | applicant too | Super Admin | program team |  |
| `POST programs/applications/{application_id}/milestones/activate` | `funding.approve` |  | Editor and up | program team |  |
| `PATCH programs/completions/{completion}/approve` | `funding.approve` |  | Editor and up | program creator only |  |
| `POST programs/milestones/{milestone}/agreements/{type}/approve` | `funding.approve` |  | Editor and up | program team |  |
| `PATCH programs/verifications/{verification}/approve` | `funding.approve` |  | Editor and up | program creator only |  |
| `POST programs/applications/{application_id}/milestones/request-changes` | `funding.reject` |  | Editor and up | program team |  |
| `PATCH programs/completions/{completion}/reject` | `funding.reject` |  | Editor and up | program creator only |  |
| `POST programs/milestones/{milestone}/agreements/{type}/reject` | `funding.reject` |  | Editor and up | program team |  |
| `PATCH programs/verifications/{verification}/reject` | `funding.reject` |  | Editor and up | program creator only |  |
| `PATCH programs/verifications/{verification}/request-modification` | `funding.reject` |  | Editor and up | program creator only |  |
| `PATCH programs/verifications/{verification}/request-audit` | `funding.assign` |  | Editor and up | program team |  |
| `POST lipr-disbursement-status-bulk` | `@other` (the controller decides) |  | none | program creator only | payment reference not tied to the caller. Mapped `@other` in Phase 1 (D-028): the route has no role check today, so with `funding.pay` the route check would refuse people the controller's creator check lets through today (for example a creator later made a Viewer) |
| `PATCH programs/disbursements/{disbursement}/mark-completed` | `funding.pay` |  | Editor and up | program creator only |  |
| `PATCH programs/disbursements/{disbursement}/mark-failed` | `funding.pay` |  | Editor and up | program creator only |  |
| `PATCH programs/disbursements/{disbursement}/reverse` | `funding.pay` |  | Editor and up | program creator only |  |
| `POST programs/milestones/{milestone}/release-funds` | `funding.pay` |  | Editor and up | program creator only |  |
| `POST programs/monitoring/reviewer-orders/{order}/site-visit/retry-payment` | `funding.pay` |  | Editor and up | program team |  |
| `POST programs/program-milestone` | `funding.pay` |  | Editor and up | program creator only | Stripe release; skips the check and release approval |
| `POST programs/program-milestone-release-bulk` | `funding.pay` |  | Editor and up | program creator only | every application in the request, checked before any charge; it had no check at all (finding S-01, fixed) |
| `POST programs/rounds/{round}/reviewer-payments` | `funding.pay` |  | Editor and up | program team |  |
| `PATCH programs/verifications/{verification}/pay-audit` | `funding.pay` |  | Editor and up | program team | pays the audit fee from the organization wallet |
| `POST programs/wallets/{wallet}/deposit` | `funding.deposit` |  | Editor and up | program creator only |  |
| `POST programs/wallets/{wallet}/deposit-status` | `funding.deposit` |  | Editor and up | program creator only |  |

### Organization wallet (`wallet`): 8 routes

| Route | Permission | Others who may call it | Role check today | Record check today | Note |
|---|---|---|---|---|---|
| `GET programs/organization-wallet` | `wallet.view` |  | all roles | same organization |  |
| `POST programs/organization-wallet/deposit` | `wallet.deposit` |  | Editor and up | owner or Super Admin |  |
| `POST programs/organization-wallet/deposit-status` | `wallet.deposit` |  | Editor and up | owner or Super Admin | payment reference not tied to the organization (finding S-14) |
| `POST programs/organization-wallet/setup` | `wallet.deposit` |  | Editor and up | owner or Super Admin |  |
| `POST programs/wallets/{wallet}/move-back` | `wallet.transfer` |  | Editor and up | owner or Super Admin | between the organization wallet and a program wallet |
| `POST programs/wallets/{wallet}/transfer` | `wallet.transfer` |  | Editor and up | owner or Super Admin | between the organization wallet and a program wallet |
| `POST programs/organization-wallet/withdraw` | `wallet.withdraw` |  | Editor and up | owner or Super Admin | keeps the emailed 6-digit code |
| `POST programs/organization-wallet/withdraw/code` | `wallet.withdraw` |  | Editor and up | owner or Super Admin | keeps the emailed 6-digit code |

### Monitoring and Evaluation (`monitoring`): 20 routes

| Route | Permission | Others who may call it | Role check today | Record check today | Note |
|---|---|---|---|---|---|
| `GET programs/monitoring/applications/{app}/analytics/impact` | `monitoring.view` | applicant too | all roles | program creator only |  |
| `GET programs/monitoring/applications/{app}/analytics/overview` | `monitoring.view` | applicant too | all roles | program creator only |  |
| `GET programs/monitoring/applications/{app}/checkpoints` | `monitoring.view` | applicant too | all roles | program creator only, or the assigned person |  |
| `GET programs/monitoring/programs/{program}/site-visit-orders` | `monitoring.view` |  | all roles | program team |  |
| `GET programs/monitoring/site-visits/{visit}` | `monitoring.view` | applicant, assigned person too | all roles | program creator only, or the assigned person, or the applicant |  |
| `POST programs/monitoring/applications/{app}/checkpoints` | `monitoring.create` |  | Editor and up | program team |  |
| `PATCH programs/monitoring/checkpoints/{checkpoint}` | `monitoring.edit` |  | Editor and up | program team |  |
| `DELETE programs/monitoring/checkpoints/{checkpoint}` | `monitoring.delete` |  | Super Admin | program team |  |
| `DELETE programs/monitoring/checkpoints/{checkpoint}/submissions` | `monitoring.delete` |  | Super Admin | program team |  |
| `POST programs/applications/{application}/close-monitoring` | `monitoring.approve` |  | Editor and up | program team |  |
| `POST programs/monitoring/reviewer-orders/{order}/site-visit/answer-fee` | `monitoring.approve` |  | Editor and up | program team |  |
| `POST programs/monitoring/reviewer-orders/{order}/site-visit/approve` | `monitoring.approve` |  | Editor and up | program team | also pays the inspector at once (needs funding.pay too) |
| `POST programs/monitoring/submissions/{submission}/verify` | `monitoring.approve` |  | Editor and up | program team |  |
| `POST programs/monitoring/reviewer-orders/{order}/site-visit/reject` | `monitoring.reject` |  | Editor and up | program team |  |
| `POST programs/monitoring/reviewer-orders/{order}/site-visit/request-changes` | `monitoring.reject` |  | Editor and up | program team |  |
| `POST programs/monitoring/submissions/{submission}/request-changes` | `monitoring.reject` |  | Editor and up | program team |  |
| `POST programs/monitoring/checkpoints/{checkpoint}/site-visit/assign` | `monitoring.assign` |  | Editor and up | program team |  |
| `PATCH programs/monitoring/site-visits/{visit}/schedule` | `monitoring.assign` |  | Editor and up | program team | Phase 10D, meetings module on (else 404) |
| `POST programs/monitoring/site-visits/{visit}/cancel` | `monitoring.assign` |  | Editor and up | program team | Phase 10D, meetings module on (else 404) |
| `POST programs/monitoring/checkpoints/{checkpoint}/send` | `monitoring.publish` |  | Editor and up | program team |  |

### Bulk import (`imports`): 21 routes

| Route | Permission | Others who may call it | Role check today | Record check today | Note |
|---|---|---|---|---|---|
| `GET programs/imports` | `imports.view` |  | all roles | no record check |  |
| `GET programs/imports/program-state/{program}` | `imports.view` |  | all roles | program team |  |
| `GET programs/imports/{import}` | `imports.view` |  | all roles | same organization |  |
| `GET programs/imports/{import}/check` | `imports.view` |  | all roles | same organization |  |
| `GET programs/imports/{import}/data/uploads/{upload}` | `imports.view` |  | all roles | same organization |  |
| `GET programs/imports/{import}/file` | `imports.view` |  | all roles | same organization |  |
| `POST programs/imports` | `imports.create` |  | Editor and up | program team |  |
| `POST programs/imports/{import}/start` | `imports.create` |  | Editor and up | program team | also needs create on what it makes (programs, suppliers, coaches) |
| `PATCH programs/imports/{import}` | `imports.edit` |  | Editor and up | program team |  |
| `POST programs/imports/{import}/ai-fix` | `imports.edit` |  | Editor and up | same organization |  |
| `POST programs/imports/{import}/ai-review` | `imports.edit` |  | Editor and up | same organization |  |
| `POST programs/imports/{import}/clear-file` | `imports.edit` |  | Editor and up | same organization |  |
| `POST programs/imports/{import}/data/chunks` | `imports.edit` |  | Editor and up | same organization |  |
| `POST programs/imports/{import}/data/complete` | `imports.edit` |  | Editor and up | same organization |  |
| `POST programs/imports/{import}/file` | `imports.edit` |  | Editor and up | same organization |  |
| `POST programs/imports/{import}/notify-applicants` | `imports.edit` |  | Editor and up | same organization |  |
| `POST programs/imports/{import}/notify-inspectors` | `imports.edit` |  | Editor and up | same organization |  |
| `POST programs/imports/{import}/notify-suppliers` | `imports.edit` |  | Editor and up | same organization |  |
| `POST programs/imports/{import}/people` | `imports.edit` |  | Editor and up | same organization |  |
| `POST programs/imports/{import}/suppliers` | `imports.edit` |  | Editor and up | same organization |  |
| `DELETE programs/imports/{import}` | `imports.delete` |  | Super Admin | same organization |  |

### Supplier directory (`suppliers`): 10 routes

| Route | Permission | Others who may call it | Role check today | Record check today | Note |
|---|---|---|---|---|---|
| `GET programs/supplier-directory` | `suppliers.view` |  | all roles | own records |  |
| `GET programs/supplier-directory/providers` | `suppliers.view` |  | all roles | no record check | search shows every provider email and phone (finding S-11) |
| `GET programs/supplier-directory/{supplierId}/assigned-milestones` | `suppliers.view` |  | all roles | own records |  |
| `GET programs/supplier-directory/{supplier_directory}` | `suppliers.view` |  | all roles | own records |  |
| `POST programs/supplier-directory` | `suppliers.create` |  | Editor and up | own records |  |
| `POST programs/supplier-directory/{supplierId}/activate` | `suppliers.edit` |  | Editor and up | own records |  |
| `POST programs/supplier-directory/{supplierId}/deactivate` | `suppliers.edit` |  | Editor and up | own records |  |
| `PATCH programs/supplier-directory/{supplier_directory}` | `suppliers.edit` |  | Editor and up | own records |  |
| `PUT programs/supplier-directory/{supplier_directory}` | `suppliers.edit` |  | Editor and up | own records |  |
| `DELETE programs/supplier-directory/{supplier_directory}` | `suppliers.delete` |  | Super Admin | own records |  |

### Service providers and trainers (`providers`): 4 routes

| Route | Permission | Others who may call it | Role check today | Record check today | Note |
|---|---|---|---|---|---|
| `GET organizations/providers` | `providers.view` |  | all roles | same organization |  |
| `GET programs/third-party-providers` | `providers.view` |  | all roles | same organization |  |
| `POST organizations/providers` | `providers.create` |  | Editor and up | owner or Super Admin |  |
| `DELETE organizations/providers/{provider}` | `providers.delete` |  | Super Admin | owner or Super Admin |  |

### Team (`team`): 8 routes

| Route | Permission | Others who may call it | Role check today | Record check today | Note |
|---|---|---|---|---|---|
| `GET organizations/team-members` | `team.view` |  | none | owner or Super Admin |  |
| `GET organizations/{organization}/reviewers` | `team.view` |  | all roles | owner or Super Admin | Business Coach Management list |
| `PATCH organizations/team-members/{teamMember}/status` | `team.edit` |  | none | owner or Super Admin | deactivate, reactivate, invite again |
| `DELETE organizations/team-members/{teamMember}` | `team.delete` |  | none | owner or Super Admin | deletes the account today |
| `POST programs/delete/role-user` | `team.delete` |  | Super Admin | owner or Super Admin | deletes the account today |
| `POST programs/update-user` | `team.assign` |  | Super Admin | owner or Super Admin | change a member role |
| `POST organization-invitations/resend` | `team.invite` |  | none | owner or Super Admin |  |
| `POST register/org-team-member` | `team.invite` |  | none | owner or Super Admin |  |

### Audit trail (`audit`): 1 route

| Route | Permission | Others who may call it | Role check today | Record check today | Note |
|---|---|---|---|---|---|
| `GET organizations/audit-logs` | `audit.view` |  | none | owner or Super Admin | export=1 needs audit.export |

### Organization settings (`settings`): 9 routes

| Route | Permission | Others who may call it | Role check today | Record check today | Note |
|---|---|---|---|---|---|
| `GET kyc` | `settings.view` | other account types, for their own | none | owner only (or a role with the kyc access type; no seeded role has it) | organization verification; for other account types it is the person's own |
| `GET kyc/status` | `settings.view` | other account types, for their own | none | owner only (or a role with the kyc access type; no seeded role has it) | organization verification; for other account types it is the person's own |
| `GET organizations/{organization}` | `settings.view` |  | all roles | same organization |  |
| `PATCH kyc` | `settings.edit` | other account types, for their own | none | owner only (or a role with the kyc access type; no seeded role has it) | organization verification; for other account types it is the person's own |
| `POST kyc` | `settings.edit` | other account types, for their own | none | owner only (or a role with the kyc access type; no seeded role has it) | organization verification; for other account types it is the person's own |
| `POST kyc/documents` | `settings.edit` | other account types, for their own | none | owner only (or a role with the kyc access type; no seeded role has it) | organization verification; for other account types it is the person's own |
| `DELETE kyc/documents/{document}` | `settings.edit` | other account types, for their own | none | owner only (or a role with the kyc access type; no seeded role has it) | organization verification; for other account types it is the person's own |
| `POST kyc/submit` | `settings.edit` | other account types, for their own | none | owner only (or a role with the kyc access type; no seeded role has it) | organization verification; for other account types it is the person's own |
| `POST programs/update-profile` | `settings.edit` |  | Super Admin | no record check |  |

### Billing and plan (`billing`): 27 routes

| Route | Permission | Others who may call it | Role check today | Record check today | Note |
|---|---|---|---|---|---|
| `GET commercial/org/ai-status` | `billing.view` |  | none | same organization |  |
| `GET commercial/org/billing/overview` | `billing.view` |  | none | same organization |  |
| `GET commercial/org/bundle-options` | `billing.view` |  | none | no record check |  |
| `GET commercial/org/continuation-requests` | `billing.view` |  | none | no record check |  |
| `GET commercial/org/credits` | `billing.view` |  | none | no record check |  |
| `GET commercial/org/invoices` | `billing.view` |  | none | no record check |  |
| `GET commercial/org/invoices/{invoice}` | `billing.view` |  | none | no record check |  |
| `GET commercial/org/invoices/{invoice}/pdf` | `billing.view` |  | none | no record check |  |
| `GET commercial/org/payments` | `billing.view` |  | none | no record check |  |
| `GET commercial/org/payments/{payment}/status` | `billing.view` |  | none | no record check |  |
| `GET commercial/org/requests` | `billing.view` |  | none | same organization |  |
| `GET commercial/org/requests/{type}` | `billing.view` |  | none | same organization |  |
| `GET commercial/org/usage` | `billing.view` |  | none | no record check |  |
| `GET programs/ai/usage/history` | `billing.view` |  | all roles | same organization |  |
| `GET trial/status` | `billing.view` |  | none | no record check |  |
| `PATCH commercial/org/controls` | `billing.edit` |  | Super Admin | owner or Super Admin |  |
| `POST commercial/org/requests/{type}` | `billing.edit` |  | Super Admin | no record check |  |
| `DELETE commercial/org/requests/{type}/draft` | `billing.edit` |  | Super Admin | no record check |  |
| `PUT commercial/org/requests/{type}/draft` | `billing.edit` |  | Super Admin | no record check |  |
| `POST trial/request-full-access` | `billing.edit` |  | none | no record check | any member can ask today |
| `POST commercial/org/continuation-requests/{continuationRequest}/approve` | `billing.approve` |  | Super Admin | no record check |  |
| `POST commercial/org/continuation-requests/{continuationRequest}/decline` | `billing.reject` |  | Super Admin | no record check |  |
| `POST commercial/org/bundle-options/{bundleOption}/purchase` | `billing.pay` |  | Super Admin | no record check |  |
| `POST commercial/org/payments/mpesa/initiate` | `billing.pay` |  | Super Admin | no record check |  |
| `POST lipr-subscription` | `billing.pay` |  | none | no record check | payment status check; no admin check today |
| `POST lipr-subscription-initiate` | `billing.pay` |  | none | owner or Super Admin |  |
| `POST lipr-subscription-quote` | `billing.pay` |  | none | owner or Super Admin |  |

### Calendar and events (`calendar`): 9 routes

| Route | Permission | Others who may call it | Role check today | Record check today | Note |
|---|---|---|---|---|---|
| `GET events` | `calendar.view` |  | all roles | own records |  |
| `GET events/{event}` | `calendar.view` |  | all roles | no record check |  |
| `POST events` | `calendar.create` |  | Editor and up | no record check |  |
| `POST event-update` | `calendar.edit` |  | Editor and up | event creator only | it had no owner check (finding S-08, fixed) |
| `PATCH events/{event}` | `calendar.edit` |  | Editor and up | event creator only | it had no owner check (finding S-08, fixed) |
| `PUT events/{event}` | `calendar.edit` |  | Editor and up | event creator only | it had no owner check (finding S-08, fixed) |
| `DELETE events/{event}` | `calendar.delete` |  | Super Admin | own records |  |
| `POST event-activate` | `calendar.publish` |  | Editor and up | event creator only | it had no owner check (finding S-08, fixed) |
| `POST event-deactivate` | `calendar.publish` |  | Editor and up | event creator only | it had no owner check (finding S-08, fixed) |

### Reports (`reports`): 2 routes

| Route | Permission | Others who may call it | Role check today | Record check today | Note |
|---|---|---|---|---|---|
| `GET programs/analytics` | `reports.view` |  | all roles | same organization |  |
| `GET programs/dashboard-stats` | `reports.view` |  | all roles | same organization |  |

## Routes that need no staff permission

### The person's own account: 47 routes

| Route | Permission if it worked | Note |
|---|---|---|
| `GET account` |  | My Wallet |
| `POST cancel-meeting` |  | one-to-one meetings and office hours |
| `GET client-schedules/{client_id}` |  | one-to-one meetings and office hours |
| `GET clients-list` |  | one-to-one meetings and office hours |
| `POST connect/{id}` |  | My Wallet |
| `POST create-meeting` |  | one-to-one meetings and office hours |
| `POST create-schedule` |  | one-to-one meetings and office hours |
| `POST delete-schedule/{id}` |  | one-to-one meetings and office hours |
| `POST lipr-onboard` |  | My Wallet |
| `POST lipr/deposit` |  | My Wallet |
| `POST lipr/deposit-status` |  | My Wallet |
| `POST lipr/initiate-withdraw` |  | My Wallet |
| `POST lipr/paybill-initiate-withdraw` |  | My Wallet |
| `POST lipr/paybill-withdraw-status` |  | My Wallet |
| `POST lipr/till-initiate-withdraw` |  | My Wallet |
| `POST lipr/till-withdraw-status` |  | My Wallet |
| `POST lipr/withdraw-status` |  | My Wallet |
| `GET meeting-people` |  | one-to-one meetings and office hours |
| `GET meetings` |  | one-to-one meetings and office hours |
| `GET messages` |  |  |
| `POST messages` |  |  |
| `POST messages/mark-read` |  |  |
| `POST messages/protection-check` |  |  |
| `GET messages/thread/{partnerId}` |  |  |
| `POST messages/typing` |  |  |
| `GET notifSetRead` |  |  |
| `GET notifications` |  |  |
| `POST notifications/clear` |  |  |
| `POST notifications/read` |  |  |
| `POST notifications/update` |  |  |
| `GET pending-tasks` |  |  |
| `POST programs/ai-privacy-ack` |  |  |
| `GET programs/ai/usage/me` |  |  |
| `POST programs/delete-user` |  |  |
| `POST respond-meeting` |  | one-to-one meetings and office hours |
| `GET schedules` |  | one-to-one meetings and office hours |
| `POST stripe/deposit` |  | My Wallet |
| `POST stripe/withdraw` |  | My Wallet |
| `GET transactions` |  | My Wallet |
| `GET user/settings` |  |  |
| `PATCH user/settings` |  |  |
| `GET user/settings/logo` |  |  |
| `DELETE user/settings/reset` |  |  |
| `DELETE users/{id}` |  |  |
| `GET users/{id}/contact` |  |  |
| `GET wallet-balances` |  | My Wallet |
| `GET withdraw-history` |  | My Wallet |

### The participant, on their own application: 16 routes

| Route | Permission if it worked | Note |
|---|---|---|
| `POST applications/claim/{uid}` |  |  |
| `POST programs/applications/{application_id}/rounds/{round_id}/answer` |  |  |
| `DELETE programs/applications/{application_id}/rounds/{round_id}/answers/{question_id}` |  |  |
| `POST programs/applications/{application_id}/rounds/{round_id}/documents` |  |  |
| `POST programs/applications/{application}/current-round/submit` |  |  |
| `GET programs/applications/{application}/rounds` |  |  |
| `DELETE programs/documents/{document_id}` |  |  |
| `GET programs/fund-release-request/{pitch_id}` |  | the applicant asks the team to release funds |
| `POST programs/match-score/{program_id}` |  |  |
| `POST programs/milestones/{milestone}/completions` |  |  |
| `POST programs/milestones/{milestone}/verifications` |  |  |
| `POST programs/monitoring/checkpoints/{checkpoint}/submit` |  | the respondent (applicant or assigned person) |
| `DELETE programs/monitoring/submission-files/{file}` |  | the respondent (applicant or assigned person) |
| `GET programs/my-applications` |  |  |
| `GET programs/my-applications/awarded` |  |  |
| `GET programs/{program_id}/sme/applications` |  |  |

### Only the person the work is assigned to (coach, inspector, auditor, provider): 18 routes

| Route | Permission if it worked | Note |
|---|---|---|
| `POST pm-audits/program/{verification}/report` |  | the project manager auditing the check |
| `POST pm-audits/program/{verification}/respond` |  | the project manager auditing the check |
| `GET programs/monitoring/assigned-checkpoints` |  |  |
| `GET programs/monitoring/reviewer/{reviewer_id}/site-visits` |  |  |
| `POST programs/monitoring/site-visits/{visit}/accept` |  |  |
| `POST programs/monitoring/site-visits/{visit}/decline` |  |  |
| `POST programs/monitoring/site-visits/{visit}/propose-fee` |  |  |
| `POST programs/monitoring/site-visits/{visit}/submit` |  |  |
| `PATCH programs/monitoring/site-visits/{visit}/meeting-link` |  | the visit officer, online visits (Phase 10D, meetings module on) |
| `GET programs/provider/work` |  |  |
| `POST programs/reviewer-orders/{order}/deliver` |  |  |
| `GET programs/reviewer/assigned-requests` |  |  |
| `GET programs/reviewer/assigned-rounds` |  |  |
| `GET programs/reviewer/assignment-counts` |  |  |
| `GET programs/reviewer/orders` |  |  |
| `GET programs/rounds/{round}/my-applications` |  |  |
| `POST programs/rounds/{round}/reviewers/accept` |  |  |
| `POST programs/rounds/{round}/reviewers/decline` |  |  |

### No sign-in: 11 routes

| Route | Permission if it worked | Note |
|---|---|---|
| `GET ai/program/{program_id}/suggestions` |  |  |
| `POST organization-invitations/accept` |  |  |
| `GET organization-invitations/{token}` |  |  |
| `GET program-industries` |  |  |
| `GET program-invites/{token}` |  |  |
| `GET program/disbursements/{disbursement}/supplier-confirm` |  | supplier confirms by emailed token (finding S-09) |
| `GET program/reject-invitation/{email}` |  |  |
| `POST programs/{program}/applications` |  | apply, signed in or as a guest |
| `GET public/applications/track/{uid}` |  |  |
| `GET public/programs/{publicId}` |  |  |
| `POST public/programs/{publicId}/match-score` |  |  |

### Any signed-in user: shared lists: 5 routes

| Route | Permission if it worked | Note |
|---|---|---|
| `GET all-events` |  |  |
| `GET programs/program-metadata` |  |  |
| `GET programs/program-metadata/{program_industry_id}` |  |  |
| `GET programs/programWritingServices` |  |  |
| `GET programs/public-programs` |  |  |

### Platform-wide data: 1 route

| Route | Permission if it worked | Note |
|---|---|---|
| `POST programs/program-metadata` |  | platform admins only; any signed-in user could overwrite it (finding S-02, fixed) |

### An entrepreneur's own organization (not the program module): 2 routes

| Route | Permission if it worked | Note |
|---|---|---|
| `POST organizations` |  |  |
| `PATCH organizations/{organization}` |  |  |

### Test tools: 6 routes

| Route | Permission if it worked | Note |
|---|---|---|
| `POST programs/rounds/{round}/applications/auto-score` |  | writes random scores; only while Test Mode is on, for the program team (finding S-05, fixed) |
| `GET programs/test-data/ai-simulations` |  |  |
| `POST programs/test-data/ai-simulations` |  |  |
| `GET programs/test-data/ai-simulations/{program}` |  |  |
| `POST programs/test-data/ai-simulations/{program}/applications` |  |  |
| `POST programs/test-data/generate-applications` |  |  |

### Method missing or empty (answers 500, 405 or does nothing): 27 routes

| Route | Permission if it worked | Note |
|---|---|---|
| `GET events/create` | `calendar.view` |  |
| `GET events/{event}/edit` | `calendar.view` |  |
| `DELETE messages/{message}` |  |  |
| `GET messages/{message}` |  |  |
| `PATCH messages/{message}` |  |  |
| `PUT messages/{message}` |  |  |
| `DELETE programs/milestones/{milestone}/deal-room/{deal_room}` | `cohorts.delete` |  |
| `GET programs/milestones/{milestone}/deal-room/{deal_room}` | `cohorts.view` | route parameter not bound: 500 |
| `PATCH programs/milestones/{milestone}/deal-room/{deal_room}` | `cohorts.edit` |  |
| `PUT programs/milestones/{milestone}/deal-room/{deal_room}` | `cohorts.edit` |  |
| `GET programs/milestones/{milestone}/disbursements` | `funding.view` |  |
| `POST programs/milestones/{milestone}/disbursements` | `funding.pay` |  |
| `DELETE programs/milestones/{milestone}/disbursements/{disbursement}` | `funding.pay` |  |
| `GET programs/milestones/{milestone}/disbursements/{disbursement}` | `funding.view` |  |
| `PATCH programs/milestones/{milestone}/disbursements/{disbursement}` | `funding.pay` |  |
| `PUT programs/milestones/{milestone}/disbursements/{disbursement}` | `funding.pay` |  |
| `PATCH programs/milestones/{milestone}/suppliers/{supplier}` | `funding.edit` | always answers 405 |
| `PUT programs/milestones/{milestone}/suppliers/{supplier}` | `funding.edit` | always answers 405 |
| `DELETE programs/milestones/{milestone}/verifications/{verification}` | `funding.edit` |  |
| `GET programs/milestones/{milestone}/verifications/{verification}` | `funding.view` |  |
| `PATCH programs/milestones/{milestone}/verifications/{verification}` | `funding.edit` |  |
| `PUT programs/milestones/{milestone}/verifications/{verification}` | `funding.edit` |  |
| `PATCH programs/reviewers/{reviewer}` | `reviews.assign` |  |
| `GET programs/rounds/{round}/questions/{question}` | `rounds.view` |  |
| `GET programs/rounds/{round}/reviewers/{reviewer}` | `reviews.view` |  |
| `PATCH programs/rounds/{round}/reviewers/{reviewer}` | `reviews.assign` |  |
| `PUT programs/rounds/{round}/reviewers/{reviewer}` | `reviews.assign` |  |

## Access engine routes (Phase 1)

Added with the access engine. They answer 404 while the engine is off for the person's organization. The controllers
check the permission again, and the services apply the safeguards.

| Route | Permission |
|---|---|
| `GET access/me` | `@personal` (your own access) |
| `GET access/catalog` | `@team`: the controller asks for `roles.view` or `team.assign` |
| `GET access/roles` | `@team`: the controller asks for `roles.view` or `team.assign` |
| `GET access/roles/{role}` | `roles.view` |
| `POST access/roles` | `roles.create` |
| `POST access/roles/{role}/clone` | `roles.duplicate` (was `roles.create` until Phase 10A) |
| `PATCH access/roles/{role}`, `PATCH access/roles/{role}/status` | `roles.edit` |
| `GET access/roles/{role}/profile-fields` | `roles.view` |
| `POST access/roles/{role}/profile-fields`, `PUT .../profile-fields/order`, `PATCH` and `DELETE .../profile-fields/{field}` | `roles.edit` |
| `GET`, `PATCH access/me/profile` | `@personal` (your own profile; an ended member is refused) |
| `DELETE access/roles/{role}` | `roles.delete` |
| `GET access/members/{user}/roles` | `team.view` (the controller asks for `team.assign`) |
| `POST`, `PATCH`, `DELETE access/members/{user}/roles...` | `team.assign` |
| `GET access/units`, `GET access/members/{user}/profile` | `team.view` |
| `POST`, `PATCH`, `DELETE access/units...`, `PATCH access/members/{user}/profile` | `team.edit` |
| `GET access/members/{user}/offboarding`, `POST access/members/{user}/offboard` | `team.delete` |
| `GET`, `POST`, `DELETE access/ownership-transfer...` | `@personal`: the service checks that you are the owner (start, confirm) or the receiver (accept), or involved (cancel) |

## Phase 10A: configure and duplicate

Phase 10 added two actions, `configure` (set-up of a program, round or funding plan) and `duplicate` (copy a program,
survey or role). The routes below moved to them. Every system role holds the new permission wherever it held the old
one (Editors hold `programs.configure`, `programs.duplicate`, `rounds.configure`, `funding.configure` and
`surveys.duplicate`; Super Admins and Admins also hold `roles.duplicate`), so nobody holding a system role gains or loses
anything (RouteRegressionTest). Only custom roles see a difference: a custom role needs the new permission.

| Route | Before | Now |
|---|---|---|
| `POST programs/programs/{program}/duplicate` | `programs.create` | `programs.duplicate` |
| `POST programs/{program}/duplicate` | `programs.create` | `programs.duplicate` |
| `POST surveys/{survey}/duplicate` | `surveys.create` | `surveys.duplicate` |
| `POST access/roles/{role}/clone` | `roles.create` | `roles.duplicate` |
| `POST programs/rounds/{round}/configuration-steps` | `rounds.edit` | `rounds.configure` |
| `POST programs/questions/import/google-form` | `rounds.edit` | `rounds.configure` |
| `PUT calendar/rounds/{round}/activity` | `rounds.edit` | `rounds.configure` |
| `PATCH programs/{program}/email-templates/language` | `programs.edit` | `programs.configure` |
| `PATCH programs/{program}/email-templates/{event}` | `programs.edit` | `programs.configure` |
| `DELETE programs/{program}/email-templates/{event}` | `programs.edit` | `programs.configure` |
| `POST programs/applications/{application}/planning-mode` | `funding.edit` | `funding.configure` |

Looked at and left as they are: `PUT calendar/requirements` (`calendar.edit`), `PATCH governance/settings`
(`settings.edit`), `PATCH groups/settings`, `POST programs/organization-wallet/setup` (`wallet.deposit`),
`PATCH commercial/org/controls` (`billing.edit`) and approval template activate / deactivate: their modules have no
`configure` action in the catalog. Round questions, program edits and milestone templates are content changes and stay
on `edit`.
