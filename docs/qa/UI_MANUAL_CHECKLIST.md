# Manual UI checklist

> Generated from the `ui:` hints in `tests/Flow/spec/*.yaml` by `php artisan flow:checklist --env=flow`. Do not edit by hand.
> Budget: about 90 minutes for the whole list. Full expected results per step: `docs/qa/FLOW_TEST_PLAN.md`.

**How to use it.** For each stage: restore the snapshot named in its heading (`php artisan flow:snapshot restore Sx --env=flow`),
set the clock shown (`php artisan flow:clock set "D+…" --env=flow`), start the LIPR stub (`php artisan flow:sandbox --stub --env=flow`),
sign in to the frontend as the actor (password `Test#Pass123!`) and tick each line when the screen shows what it says.
Payments only complete when you answer them: `php artisan flow:sim-lipr success --env=flow`. Emails: `php artisan flow:mail --env=flow --links`.

On every screen also check: no error toast or console error, no "undefined"/"null" text, dates as DD/MM/YYYY, amounts with the
currency, statuses with their colour, user and AI text shown as plain text (no HTML runs).
A line marked **known issue** shows what the design expects; today the screen will differ as the finding says (docs/qa/FINDINGS.md).

## S1 Commercial onboarding (request to launched contract)

_Start: restore S0, clock "D-8 09:00"._

- [ ] **S1.0** · Website › Request a proposal (form) · as guest: The public request form loads its settings, with no prices → see: honeypot_field "website"; sources 2 items
- [ ] **S1.1** · Website › Request a proposal › Thank-you message · as guest: The program owner requests a proposal on the website (lead `new` / `request_proposal`, account opened, staff told) → see: link_sent true; email to po@hff.test "Set your password to continue your proposal request"; email to team@flow.test
- [ ] **S1.2** · Website › Start a pilot · as guest: A second organization asks to start a pilot (lead `start_pilot`, pilot wording, no prices) → see: link_sent true; message contains "pilot request"; email to pilot.lead@flow.test "Set your password to continue your pilot request"
- [ ] **S1.10a** · Frontend /organization-invitations/accept?token=… · as guest: The program owner opens the emailed link (set-password page for the account the request opened) → see: email "po@hff.test"; organization_name "Harvest Forward Foundation"; expired false; password_only true
- [ ] **S1.10b** · Frontend › Choose a password · as guest: The program owner sets a password (account claimed; no token is returned, they sign in next) → see: message "Your account is ready."
- [ ] **S1.10c** · Frontend /login → /request/proposal · as guest: The program owner signs in: until the first invoice is paid the account opens only its request (request-only key, no token) → see: code "request_only"; auth false; request_type "proposal"
- [ ] **S1.1d** · Frontend /request/proposal (private request form) · as po (po@hff.test): The program owner completes the private proposal request (lead moves to `scoping`, auto scope v1, no-price auto-reply) → see: email to po@hff.test "Thank you for your interest in Tujitume"; email "New request to price: Harvest Forward Foundation"
- [ ] **S1.3** · Staff console /admin/commercial#/leads › lead · as admin1 (admin1@flow.test): admin1 finds the lead and moves it to discovery → see: status.value "discovery"
- [ ] **S1.3b** · Staff console › lead › Scope · as admin1 (admin1@flow.test): admin1 records scope v1 for the lead (status scoping) → see: version 1 — **known issue F-103**
- [ ] **S1.3d** · Staff console › Pricing settings · as admin1 (admin1@flow.test): admin1 saves the pricing rules of A.2 (single-admin mode takes them into use at once) → see: message contains "Saved"
- [ ] **S1.3f** · Staff console › Costing › Cost items · as admin1 (admin1@flow.test): admin1 adds the platform cost of 200 per month (fixed allocation)
- [ ] **S1.4** · Staff console › Calculator · as admin1 (admin1@flow.test): admin1 runs the calculator with A.2 (2,200 / 1,100 / 1.125; first invoice 3,700; nothing saved) → see: implementation.cost ≈ 1000; implementation.recommended_minor 220000; subscription.cost_base ≈ 550; subscription.recommended_floor_minor 110000; subscription.included_credits_ai_cost ≈ 150
- [ ] **S1.5** · Staff console › Calculator › Save to proposal · as admin1 (admin1@flow.test): admin1 saves the proposal draft (pilot discount needs approval, concession "pilot adoption" until D+90) → see: status.value "draft"; violations contains "{"code":"pilot_discount","severity":"needs_approval","covered":true}"
- [ ] **S1.6a** · Staff console › Proposal › Submit for approval · as admin1 (admin1@flow.test): admin1 submits the proposal for approval (admin2 is told)
- [ ] **S1.6b** · Staff console › Approvals · as admin2 (admin2@flow.test): admin2 approves the proposal (approval recorded, concession time-limited)
- [ ] **S1.7** · Staff console › Proposal › Send · as admin1 (admin1@flow.test): admin1 sends the proposal; the customer gets the email with the link → see: email to po@hff.test "Your Tujitume proposal"
- [ ] **S1.7b** · Frontend /proposal/{token} · as guest: The customer opens the link: 7 sections, USD 1,500 normal and 1,200 pilot price, the exact end date, no internal data → see: sections 7 items; organization_name "Harvest Forward Foundation"; can_accept true
- [ ] **S1.8** · Frontend /proposal/{token} › Accept · as guest: The customer accepts through the link (name, email, time and IP recorded; contract created; staff told) → see: status.value "accepted"
- [ ] **S1.9a** · Staff console › Contracts › contract · as admin1 (admin1@flow.test): (today) The contract already exists (made on acceptance): 409 contract_exists; it is pending and its checklist is complete → see: status.value "pending"; control_mode "admin_approval"; first_invoice_minor 370000
- [ ] **S1.11** · Staff console › Contracts › Launch · as admin1 (admin1@flow.test): admin1 launches the contract (active; first invoice USD 3,700 issued; the trial email tells the owner the account locks if the trial ends unpaid, with a pay link; 300 credits) → see: email to po@hff.test "7-day Tujitume trial has started" — **known issue F-107**
- [ ] **S1.11b** · Frontend /invoice/… (emailed link) · as guest: The program owner opens the emailed invoice link and sees the first invoice (USD 3,700); no sign-in is needed
- [ ] **S1.11c** · Staff console › Invoices › Record payment · as admin1 (admin1@flow.test): admin1 records the bank payment of the first invoice (paid; the rest of the period's credits added) → see: status.value "succeeded"; email to po@hff.test "Payment received"
- [ ] **S1.11d** · Frontend /login · as po (po@hff.test): The first invoice is paid, so the program owner signs in to the dashboard (token)
- [ ] **S1.11e** · Frontend › Billing › Invoices · as po (po@hff.test): The program owner sees the first invoice (USD 3,700) in billing
- [ ] **S1.12** · Frontend › Billing › AI credits · as po (po@hff.test): The program owner's billing shows 300 credits available and nothing used → see: totals.available ≈ 300; totals.used_this_period ≈ 0; totals.total_this_period ≈ 300 — **known issue F-108**
- [ ] **E-1.get** · Frontend › Billing · as po (po@hff.test): 

## S2 Program setup

_Start: restore S1, clock "D+0 09:00"._

- [ ] **S2.0o** · Staff console › Demo requests › Invite by email · as admin1 (admin1@flow.test): A second organization (OtherCorp) for the isolation checks: staff send it a one-time sign-up link (a request account has no dashboard until its first invoice is paid) → see: email to po@othercorp.test
- [ ] **S2.0o2** · Frontend /auth/create/program?invite=… · as guest: The OtherCorp owner creates the organization account from the link (no plan or contract yet)
- [ ] **S2.0t.invite** · Settings › Team › Invite member · as po (po@hff.test):  → see: email_sent true; email "You've been invited to join Harvest Forward Foundation"
- [ ] **S2.0t.accept** · Frontend /organization-invitations/accept · as guest: 
- [ ] **S2.0x.invite** · Reviewer Management › Invite Business Coach · as po (po@hff.test):  → see: email "Business Coach for Harvest Forward Foundation"
- [ ] **S2.0m** · Settings › Team · as po (po@hff.test): The team list shows the four members as active
- [ ] **S2.1** · Programs › New program (wizard: basics, funding, dates) · as po (po@hff.test): The PO creates the program with the core fields only (A.3), answer 201 — **known issue F-201**
- [ ] **S2.1w** · Program settings › Visibility · as po (po@hff.test): Workaround: the PO hides the program (today `visible` defaults to true) → see: success true
- [ ] **S2.1c** · Program › Wallet · as po (po@hff.test): The program owner reads the program wallet (inactive, empty, KES) → see: wallet.status "inactive"; wallet.currency "KES"
- [ ] **S2.1e** · Program › Round › Review method › AI privacy notice · as po (po@hff.test): The PO gives the AI privacy acknowledgment for the organization → see: success true; provider "groq"
- [ ] **S2.4a** · Program › Round 1 › Setup · as po (po@hff.test): The PO configures Round 1 "Public Application" (owner review, manual advancement, manual review, 2 knockouts, pitch deck) → see: success true
- [ ] **S2.4c** · Program › Add round · as anyone: Round 2 is saved as designed (round 2, draft, one knockout question)
- [ ] **S2.5a** · Program › Round 1 › Questions · as po (po@hff.test): The PO adds Round 1 question ‹item.key› _(repeat for each item)_ → see: success true
- [ ] **S2.5b** · Program › Round 2 › Questions · as po (po@hff.test): The PO adds Round 2 question ‹item.key› _(repeat for each item)_
- [ ] **S2.6** · Program › Round 2 › Review method › AI criteria · as po (po@hff.test): The PO saves the Round 2 AI criteria (5 dimensions, 4 keywords, one desired response, instructions); Round 1 has none → see: ai_review_config.dimensions 5 items; ai_review_config.priority_keywords contains "cold chain"
- [ ] **S2.7** · Program › Round 2 › Reviewers › Assign · as po (po@hff.test): The PO assigns ‹item.key› to Round 2 _(repeat for each item)_ → see: success true; acceptance_status "pending"; email "Applications Assigned for Review"
- [ ] **S2.8** · Reviewer › Requests › Accept · as {{item.key}}: ‹item.key› accepts the Round 2 assignment (queue position ‹item.queue›) _(repeat for each item)_ → see: email to po@hff.test "Business Coach Accepted Assignment"
- [ ] **S2.8c** · Reviewer › Requests › Decline · as rev_d (rev.d@flow.test): Reviewer D declines; the PO is told → see: email to po@hff.test "Business Coach Declined Assignment" — **known issue F-212**
- [ ] **S2.9** · Program › Wallet › Deposit · as po (po@hff.test): The PO deposits to the program wallet by M-Pesa (STK push) → see: success true
- [ ] **S2.9f** · Organization wallet › Set up · as po (po@hff.test): The PO sets up the organization wallet (LIPR account created) → see: message "Organization wallet set up."
- [ ] **S2.9g** · Organization wallet › Deposit · as po (po@hff.test): The PO deposits KES 1,000,000 to the organization wallet (STK push to the success test number) → see: message "Check the phone to approve the payment."
- [ ] **S2.9o** · Program › Wallet › Move from organization wallet · as po (po@hff.test): The PO moves KES 999,000 from the organization wallet to the program wallet (with the KES 1,000 deposited directly, the program has 1,000,000) → see: message "Transfer successful."; new_balance 1000000
- [ ] **S2.10a** · Program › Round 1 › Configuration checklist · as po (po@hff.test): The PO confirms the Round 1 configuration step ‹item.value› _(repeat for each item)_ → see: message "Step confirmed."
- [ ] **S2.10** · Program › Round 1 › Publish · as po (po@hff.test): The PO publishes Round 1 (opens on D+7); the program becomes published and visible → see: success true; opens_now false
- [ ] **S2.10c** · Programs (public listing) · as po_other (po@othercorp.test): The program is in the public listing, not yet accepting applications → see: items[id=‹ref:program.id›].accepting_applications false; items[id=‹ref:program.id›].applications_closed_reason "Applications have not opened yet."
- [ ] **S2.10d** · Public program page · as guest: Applicants see the AI-assisted review notice for Round 2 on the public program page

## S3 Applicants apply to Round 1

_Start: restore S2, clock "D+6 09:00"._

- [ ] **S3.0r** · Frontend /register (business owner) · as guest: Applicant ‹item.key› creates an account (business owner) _(repeat for each item)_
- [ ] **S3.1** · Programs › Discover · as applicant01 (applicant01@flow.test): An applicant finds the program in the listing, accepting applications → see: items[id=‹ref:program.id›].accepting_applications true; items[id=‹ref:program.id›].status.value "open"
- [ ] **S3.1b** · Programs › Apply (form) · as applicant01 (applicant01@flow.test): The application form shows the Round 1 questions without match points, target answers or knockout answers → see: application_round.questions 13 items; application_round.knockout_questions 2 items
- [ ] **S3.3** · Programs › Apply › Match score preview · as applicant01 (applicant01@flow.test): The applicant previews the match score (90) and sees only matched / partial / not matched per question → see: match_score 90; below_threshold false; breakdown_for_applicant 7 items; breakdown_for_applicant[question_id=‹ref:question.R1.counties.id›].status "partial"
- [ ] **S3.4** · Programs › Apply › Submit · as applicant01 (applicant01@flow.test): APP-001 applies (answers, knockouts, certificate, pitch deck) and also sends a forged match_score 100 → see: status "pending"; round_status "submitted"; match_score 90; knockout_status "passed"; email to applicant01@flow.test "Thank you for applying to FLOW | Harvest Forward Fund"
- [ ] **S3.6** · Dashboard › My applications · as applicant01 (applicant01@flow.test): The applicant's own applications list shows one application with a status badge → see: pitches 1 items; pitches.0.status.value "pending"; pitches.0.status.color "info"
- [ ] **S3.7** · Program › Applications · as po (po@hff.test): The PO sees ten applications with the A.5 match scores → see: pitches 10 items; pitches[id=‹ref:app.APP-001.id›].match_score 90; pitches[id=‹ref:app.APP-010.id›].match_score 75; pitches[id=‹ref:app.APP-004.id›].below_threshold true; pitches[id=‹ref:app.APP-001.id›].score_breakdown 7 items

## S4 Round 1 decisions and Round 2 submissions

_Start: restore S3, clock "D+38 08:00"._

- [ ] **S4.1** · Program › Round 1 › Applications · as po (po@hff.test): The PO lists the ten Round 1 applications with their match scores → see: applications 10 items; applications[id=‹ref:app.APP-001.id›].match_score 90; applications[id=‹ref:app.APP-002.id›].match_score 85; applications[id=‹ref:app.APP-003.id›].match_score 60; applications[id=‹ref:app.APP-004.id›].match_score 50
- [ ] **S4.1c** · Program › Application detail · as po (po@hff.test): The PO sees the full match-score breakdown and a working document link → see: pitch.score_breakdown 7 items; pitch.score_breakdown[question_id=‹ref:question.R1.counties.id›].earned_points 10
- [ ] **S4.3** · Program › Application › Accept · as po (po@hff.test): The PO accepts ‹item.key› into Round 2 _(repeat for each item)_ → see: success true; email "Semi-Final Panel Review"
- [ ] **S4.4** · Program › Application › Reject · as po (po@hff.test): E-3: APP-010's match score (75) did not accept it; the PO rejects APP-008 ("insufficient traction") → see: email to applicant08@flow.test "An update on your application"
- [ ] **S4.5r** · Email › Your pilot price ends on … · as anyone: D+60, 30 days before the pilot price ends (D+90): the daily task reminds the account administrator → see: email to po@hff.test
- [ ] **S4.6** · Program › Round 1 › Finalize · as po (po@hff.test): After the review period the PO finalizes Round 1 (7 advanced, 3 not selected) → see: advanced 7
- [ ] **S4.7** · Program › Round 2 › Publish · as po (po@hff.test): The PO publishes Round 2 (opens D+70) → see: opens_now false
- [ ] **S4.8h** · Application › Round 2 (answers save as you go) · as applicant01 (applicant01@flow.test): APP-001 answers Round 2 question ‹item.q› _(repeat for each item)_
- [ ] **S4.8** · Application › Round 2 › Submit · as applicant01 (applicant01@flow.test): APP-001 submits Round 2 with the pitch deck and business plan → see: status "submitted"; email to applicant01@flow.test "Thank you for applying"

## S5 Round 2 review: assignment, AI reports, credits, scoring, delivery

_Start: restore S4, clock "D+71 13:00"._

- [ ] **S5.1** · Program › Round 2 › Applications (Reviewer column) · as anyone: System: the seven submitted applications are dealt to A, B and C (near-even 3/2/2, caps 3/3/2) — **known issue F-500**
- [ ] **S5.1a** · Reviewer › Requests › Accept · as {{item.key}}: ‹item.key› accepts Round 2 again (queue position ‹item.queue›); the applications are dealt _(repeat for each item)_ → see: email "Applications Assigned for Review"; email to po@hff.test "Business Coach Accepted Assignment"
- [ ] **S5.1c.my-applications** · Reviewer › Round 2 › My applications · as {{ref:assignee.[item.key]}}: 
- [ ] **S5.2** · Application › AI report · as po (po@hff.test): ‹item.key›: the AI report is ready, AI-labelled, with the A.7 suggested total and cited findings _(repeat for each item)_ → see: status "ready"; origin "ai"; mode "ai_assisted"; suggested_scores 5 items
- [ ] **S5.2b** · Program › Round 2 › AI review overview · as po (po@hff.test): All seven reports are ready; verified-quote ratio is at least 0.8 except APP-003 → see: review_method "ai_assisted"; counts.ready 7; applications 7 items
- [ ] **S5.3** · Organization › AI credits · as anyone: Credits: 20 per review + 2 per document page; reserve/release/consume in the ledger; class customer; 70% alert once, 85% not → see: email to po@hff.test "You have used 70% of your AI credits"; email to po@hff.test "85%"
- [ ] **S5.4a** · Application › AI report (AI badge, provenance, evidence links) · as {{ref:assignee.APP-003}}: The coach opens APP-003's AI report; every finding is labelled AI and links its evidence → see: origin "ai"; findings 4 items
- [ ] **S5.4r** · Email › Your pilot price ends on … · as anyone: Pilot price reminders 14 days (D+76) and 7 days (D+83) before it ends: one mail each, nothing in between _(repeat for each item)_
- [ ] **S5.5** · Reviewer › Application › Start review · as {{ref:assignee.APP-001}}: D+101 (Round 2 closed): the coach of APP-001 starts the review
- [ ] **S5.6** · Reviewer › Application › Score (AI suggestion pre-filled) · as {{ref:assignee.[item.key]}}: ‹item.key›: its coach submits the A.7 scores (form started from the AI suggestion) → total ‹item.total› _(repeat for each item)_ → see: rubric_mode "weighted"; ai_action "edited"
- [ ] **S5.7** · Program › Round 2 › Business Coach orders · as anyone: Every coach's order delivered itself when their scoring was done; the team was told each time → see: email to po@hff.test "Round Scoring Complete — Ready to Finalize"
- [ ] **S5.7b** · Program › Round 2 › Orders › Request modification · as po (po@hff.test): The PO asks coach B to revise their work; B is told → see: email to rev.b@hff.test "Modification Requested — Action Required"
- [ ] **S5.7d** · Reviewer › Orders › Deliver · as rev_b (rev.b@hff.test): B delivers again; the PO is told → see: email to po@hff.test "Business Coach Work Submitted for Review"
- [ ] **S5.7f** · Reviewer › Orders · as rev_c (rev.c@flow.test): The coach sees their orders with the paid-threshold flag → see: data[id=‹ref:order.rev_c.id›].paid_threshold_met true; data[id=‹ref:order.rev_c.id›].payment_status.value "unpaid"

## S6 Finalize Round 2, winners, Business Coach payments

_Start: restore S5, clock "D+130 17:00"._

- [ ] **S6.0b** · Program › Round 2 › Finalize (preview) · as po (po@hff.test): D+131: the finalize preview shows the five awardees, the two not selected and the coach pay → see: can_finalize true; is_final_round true; rule contains "65"; advanced 5 items
- [ ] **S6.1** · Program › Round 2 › Finalize · as po (po@hff.test): The PO finalizes Round 2: 5 awarded, 2 not selected → see: advanced 5; not_selected 2
- [ ] **S6.2a** · Program › Round 2 › Orders › Approve · as po (po@hff.test): The PO approves the coaches' delivered work (‹item.key›) _(repeat for each item)_
- [ ] **S6.2c** · Settings › Payouts · as rev_c (rev.c@flow.test): Coach C sets up an M-Pesa (LIPR) payout wallet
- [ ] **S6.2d** · Program › Round 2 › Orders › Pay · as po (po@hff.test): The PO sends C's payment: one LIPR wallet transfer of 100 from the organization account → see: message contains "1 reviewer payment was sent over LIPR"; email to rev.c@flow.test

## S7 Funding setup: planning mode, milestones, suppliers, pre-agreements, plan review, activation

_Start: restore S6, clock "D+132 09:00"._

- [ ] **S7.1** · Deal room › Funding setup › Planning mode · as po (po@hff.test): The PO sets APP-001's planning mode to hybrid → see: success true
- [ ] **S7.2a** · Deal room › Funding setup › Add milestone · as po (po@hff.test): M1 Equipment procurement, 380,000, MPRV required (two MPRV file questions) → see: is_template true; status "pending"; fund_release_status "locked"
- [ ] **S7.3a** · Organization › Supplier directory › Add · as po (po@hff.test): Supplier S1 (paybill 400200, account GL-001) is added; S1 gets a welcome email → see: email to supplier1@flow.test "has added you as a supplier"
- [ ] **S7.3c** · Deal room › Milestone 1 › Suppliers · as po (po@hff.test): S1 is assigned to M1 (direct to supplier, quoted 380,000) → see: success true; payment_route "direct_to_supplier"
- [ ] **S7.4** · Deal room › Milestone › Pre-agreement chat · as applicant01 (applicant01@flow.test): The applicant comments on ‹item.m›.‹item.type› _(repeat for each item)_
- [ ] **S7.6b** · Deal room › Milestone 1 › Edit (applicant) · as applicant01 (applicant01@flow.test): The applicant edits an allowed field of M1 (JSON)
- [ ] **S7.7** · Deal room › Funding setup › Submit plan · as applicant01 (applicant01@flow.test): The applicant submits the plan; the team is told → see: email to po@hff.test
- [ ] **S7.8** · Deal room › Funding setup › Activate · as po (po@hff.test): The PO activates the plan: milestones live, setup completed, award 950,000; the applicant is told → see: total_amount 950000; email to applicant01@flow.test

## S8 Escrow funding and MPRV verification

_Start: restore S7, clock "D+140 09:00"._

- [ ] **S8.2** · Deal room › Milestone 1 › MPRV · as applicant01 (applicant01@flow.test): The applicant submits M1's MPRV with the quotation and the supplier invoice; the team is told → see: decision "pending"; verification_type "mprv"; email to po@hff.test
- [ ] **S8.3** · Deal room › Milestone 1 › MPRV › Approve · as po (po@hff.test): The PO approves M1's MPRV: M1 approved for release; the applicant is told → see: message contains "ready for disbursement"; email to applicant01@flow.test
- [ ] **S8.1** · Deal room › Fund escrow · as po (po@hff.test): The PO funds APP-001's escrow by M-Pesa STK (success number)

## S9 Fund release and disbursement

_Start: restore S8, clock "D+150 09:00"._

- [ ] **S9.1b** · Deal room › Milestone 1 › Release funds · as po (po@hff.test): M1 release: processing, one disbursement of 380,000 in progress; supplier S1, the applicant and the PO are told → see: email to supplier1@flow.test "Your Payment Is on the Way"; email to applicant01@flow.test; email to po@hff.test
- [ ] **S9.3** · Email › Confirm receipt (public page) · as guest: Supplier S1 confirms receipt; the PO is told → see: message contains "Receipt confirmed"

## S10 Milestone completion

_Start: restore S9, clock "D+160 09:00"._

- [ ] **S10.1** · Deal room › Milestone 1 › Report completion · as applicant01 (applicant01@flow.test): The applicant reports M1 complete with notes and proof files; the team is told → see: decision "pending"; email to po@hff.test

## S11 Monitoring and evaluation

_Start: restore S10, clock "D+165 09:00"._

- [ ] **S11.1a** · Deal room › Monitoring › Add checkpoint · as po (po@hff.test): The PO creates CP1 (site visit, answered by the applicant); the applicant is told → see: email to applicant01@flow.test
- [ ] **S11.2** · Deal room › Monitoring › CP1 › Submit · as applicant01 (applicant01@flow.test): The applicant reports CP1: report, KPI actuals, three beneficiaries and two files; the PO is told → see: status "submitted"; files 2 items; beneficiary_list 3 items; email to po@hff.test
- [ ] **S11.4** · Deal room › Monitoring › CP1 › Assign site visit · as po (po@hff.test): The PO sends coach C on CP1's site visit (fee 80); C is told → see: status "scheduled"; order.work_status "assigned"; order.acceptance_status "pending"; order.payment_status "unpaid"; order.fee_amount ≈ 80
- [ ] **S11.5b** · Coach › Site visits › Submit report · as rev_c (rev.c@flow.test): C files the report (observations, risks, GPS, two photos): visit completed, order delivered, the PO is told → see: status "completed"; order.work_status "delivered"; gps_lat ≈ -1.2921; email to po@hff.test
- [ ] **S11.6c** · Deal room › Monitoring › Site visit › Approve · as po (po@hff.test): The PO approves the visit: CP1 verified, the 80 fee goes out by one wallet transfer → see: payment.ok true; payment_status "pending"
- [ ] **S11.7** · Coach › Site visits · as rev_c (rev.c@flow.test): C's own site-visit list shows the visit completed and paid → see: 0.status "completed"; 0.order.work_status "approved"; 0.order.payment_status "completed"

## S12 Analytics and closing monitoring

_Start: restore S11, clock "D+262 09:00"._

- [ ] **S12.1a** · Deal room › Monitoring › Analytics · as po (po@hff.test): Overview: reports 66.7%, verified 66.7%, funding coverage 100% → see: top_stats.submission_completion ≈ 66.7; top_stats.success_completion ≈ 66.7; top_stats.funding_coverage ≈ 100; top_stats.approved_advances 1; evaluation_summary.on_hand_districts 1
- [ ] **S12.3** · Deal room › Monitoring › Close monitoring · as po (po@hff.test): The PO closes APP-001's monitoring (CP3 still open): APP-001 completed; the applicant and the team are told → see: message contains "1 checkpoint(s) not verified"; status "completed"; open_checkpoints 1; email to applicant01@flow.test "Your program is complete"; email to po@hff.test

## S13 AI-only program and credits

_Start: restore S12, clock "D+263 06:00"._

- [ ] **S13.0h** · Staff console › Contracts › Edit end date · as admin1 (admin1@flow.test): Staff extend the contract by a year past the pilot; the pilot price end (30 May) stays as it was → see: end_date "2028-05-27"; discount_expiry_date "2027-05-30"
- [ ] **S13.0l** · Staff console › Invoices › Record payment · as admin1 (admin1@flow.test): admin1 records the PO's bank payment of invoice ‹item.id› _(repeat for each item)_ → see: status.value "succeeded"
- [ ] **S13.1a** · Programs › New program · as po (po@hff.test): The PO creates the AI-only program (two rounds, 5 awards) — **known issue F-201**
- [ ] **S13.1g** · Program › Round 2 › Review method › AI only (consent) · as po (po@hff.test): The PO confirms AI-only review for Round 2: the owner alone decides, no reviewers
- [ ] **S13.1j** · Programs › Apply · as {{item.account}}: ‹item.key› applies to the AI-only program _(repeat for each item)_
- [ ] **S13.2b** · Staff console › Contracts › Adjust credits · as admin1 (admin1@flow.test): Staff take 268 credits off (FLOW test set-up: the period is nearly used, 32 left)
- [ ] **S13.2e** · Program › Round 2 › AI review › Run again · as po (po@hff.test): Six minutes later the PO runs APP-001's review again: AI scores saved (source ai), 20 credits charged (12 left) → see: email to po@hff.test "You have used 85% of your AI credits"
- [ ] **S13.2j** · Billing & AI usage · as po (po@hff.test): The PO's AI status says paused and points at the open request → see: paused true
- [ ] **S13.3a** · Billing & AI usage › Requests › Approve · as po (po@hff.test): The PO approves the request with the 250-credit bundle: an invoice of 250.00 is issued; work stays paused until it is paid → see: email to po@hff.test "AI usage request approved"; email to po@hff.test
- [ ] **S13.3b** · Staff console › Invoices › Record payment · as admin1 (admin1@flow.test): admin1 records the bundle payment: 250 credits added and the six paused reviews finish on their own → see: email to po@hff.test "Credits added: 250 credits"
- [ ] **S13.5c** · Program › Round 2 › Finalize · as po (po@hff.test): The PO finalizes on the AI totals: 5 awarded (001, 002, 007, 004, 003), 006 and 005 below 65 → see: advanced 5; not_selected 2

## S13M Commercial reports, renewal draft and AI controls

_Start: restore S13, clock "D+271 09:00"._

- [ ] **S13.4a** · Staff console › Reports › Margin (by customer) · as admin1 (admin1@flow.test): Margin by customer: HFF 28 events, 382 credits, 1,505,000 invoiced; free tier flagged, cost 0 → see: group_by "customer"; rows 1 items; note contains "free tiers"
- [ ] **S13.4b** · Staff console › Reports › Margin (by program) · as admin1 (admin1@flow.test): Margin by program: AI-assisted 20 events / 242 credits (reviews and pages), AI-only 8 events / 140 credits → see: rows 2 items
- [ ] **S13.4d** · Staff console › Reports › Usage classes · as admin1 (admin1@flow.test): Usage classes: 14 customer reviews and 13 document analyses charged; the provider failure (E-6) 1 event, 0 credits → see: data 3 items
- [ ] **S13.4e** · Staff console › Reports › Free tier · as admin1 (admin1@flow.test): Free tier: the 14 reviews ran on the provider's free tier (tokens counted, direct cost 0) → see: note contains "reference (paid-equivalent) cost"
- [ ] **S13.4f** · Staff console › Reports › Credits · as admin1 (admin1@flow.test): Credits sold vs consumed: 675 included and 250 bundle (25,000) allotted; 382 consumed; no pay-as-you-go → see: allotted 2 items; consumed "382.0000"; payg "0.0000"
- [ ] **S13.4g** · Staff console › Health · as admin1 (admin1@flow.test): Metering health: enabled, metering on, enforcement enforce; no open failures, no drift → see: open_failures 0; drift []
- [ ] **S13.4h** · Billing & AI usage › Usage · as po (po@hff.test): The PO's usage page: 382 credits by program and by action, credits only (E-1: no cost, provider or margin data) → see: total_credits "382.0000"
- [ ] **S13.6a** · Staff console › Contracts › Draft renewal · as admin1 (admin1@flow.test): Staff draft the renewal from how the contract went: pilot discount dropped, suggestions stored on a draft proposal
- [ ] **S13.6b** · Staff console › Proposals › Renewal draft · as admin1 (admin1@flow.test): The draft proposal has no pilot price, keeps the normal 1,500 and carries the suggestions → see: status.value "draft"
- [ ] **S13.7a** · Billing & AI usage › Controls · as po (po@hff.test): The PO switches to hard stop → see: contract.control_mode hard_stop; contract.monthly_cap null; ai_paused.paused false
- [ ] **S13.7c** · Billing & AI usage › AI status banner · as po (po@hff.test): Hard stop, no credits: AI is paused (credits used up); no approval request is offered → see: paused true; reason "credits_exhausted"; message contains "Add credits in Billing & AI usage"; open_continuation_request_id null

## S13V Assignment variants: manual (FLOW-MAN) and round-robin (FLOW-RR)

_Start: restore S13M, clock "D+272 09:00"._

- [ ] **S13.8a** · Programs › New program · as po (po@hff.test): FLOW-MAN: the PO creates the manual-assignment program — **known issue F-201**
- [ ] **S13.8d** · Program › Round 1 › Reviewers › Assign (percentage) · as po (po@hff.test): FLOW-MAN: the PO adds ‹item.key› with ‹item.pct›% of the applications _(repeat for each item)_
- [ ] **S13.8i** · Reviewer › Requests › Accept · as {{item.key}}: FLOW-MAN: ‹item.key› accepts (queue ‹item.queue›); manual mode still deals nothing _(repeat for each item)_
- [ ] **S13.8k** · Program › Round 1 › Applications › Assign to Business Coach · as po (po@hff.test): FLOW-MAN: the PO assigns APP-001 to APP-004 to A (60% of 7 = 4) → see: assigned 4
- [ ] **S13.9h** · Reviewer › Requests › Accept · as rev_b (rev.b@hff.test): FLOW-RR: B accepts first (queue 1) and takes both waiting applications → see: queue_position 1

## S14 Cross-cutting checks: uncontracted AI, tenant holes, unsafe text

_Start: restore S13V._

- [ ] **NEG-3a** · Billing & AI usage (OtherCorp): no pause banner · as po_other (po@othercorp.test): NEG-3: OtherCorp has no contract; its AI status is not paused → see: paused false
- [ ] **S14.1** · Organization › Supplier directory: the name shows the tags as text, no alert; Export CSV: the contact and city cells start with ' (text, not a formula) · as po (po@hff.test): Script and spreadsheet-formula text in a supplier record is stored and returned as plain text → see: legal_name "FLOW | <script>alert('xss')<\/script><img src=x onerror=alert(1)> Supplies"; contact_person "=HYPERLINK(\"http:\/\/evil.example\",\"click\")"

_138 screens._
