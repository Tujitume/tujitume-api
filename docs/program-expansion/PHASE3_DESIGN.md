# Phase 3 design: Cohort Management

Gate 2 note, 2026-12-23. Builds Q-01 (a) and Q-02: "Program Dealroom" is renamed **Cohort Management**, and real
cohorts live inside it. The deal room (one workspace per awarded application: funding setup, checks, final approval,
monitoring) stays as it is and opens from the cohort page. Module key `cohorts` (catalog module `cohorts`).

## 1. Switch

- `COHORTS_MODULE_ENABLED` (platform, default off) + the access engine on for the organization + the module switched
  on for it (Admin › Access engine, or `PROGRAM_MODULES_ALL_ORGANIZATIONS`). See MODULE_CONVENTIONS section 2.
- **Off**: every `api/v1/cohorts...` and `api/v1/my/cohorts` route answers 404; the deal room works exactly as today;
  cohort-scoped role assignments (if any were made while it was on) reach nothing.
- The label rename (section 9) is not behind the switch: it is visible text only.

## 2. Tables (migration `2026_12_23_200001_create_cohorts_tables.php`, additive)

| Table | Columns |
|---|---|
| `cohorts` | organization, program, name (unique per program among cohorts not deleted), description, status (`draft`, `active`, `completed`, `archived`), `starts_on`, `ends_on`, capacity (null = no limit), `created_by`, soft delete |
| `cohort_members` | cohort, organization, program, application, user (the applicant's account), `joined_at`, `left_at` (null = current member), `left_reason`, `added_by`, `removed_by`. One row per cohort and application: someone who left and is added again gets the same row back. |

Staff are not stored here: they are role assignments of the access engine with `scope_type = cohorts` and one
`access_assignment_targets` row (`target_type = cohort`) per cohort.

## 3. Rules

- **Who can join** (eligibility): an application of the cohort's program whose status is `approved` (selected) or in
  the deal room (`awarded`, `in_monitoring`, `completed`). Drafts, pending, under review, waitlisted, rejected and
  withdrawn applications cannot join.
- **One cohort at a time per program**: an application is a current member of at most one cohort of its program. To
  change, use **Move**.
- **Capacity**: current members never exceed it. A bulk add that does not fit is refused as a whole (`cohort_full`,
  with the seats left). Capacity cannot be set below the current member count.
- **Status**: members can be added or moved in only while the cohort is `draft` or `active`. `completed` keeps its
  members (history; can be reopened to `active`). `archived` is final: every current member leaves (reason "Cohort
  archived"); only delete is possible afterwards. `ends_on` must not be before `starts_on`.
- **Remove** needs a reason (3 to 500 characters). It is kept in the member row and the audit log; it is not shown to
  the participant.
- **Delete** (soft): current members leave (reason "Cohort deleted") and the cohort's staff targets are removed (their
  access refreshes at once). Super Admin and Admin only (`cohorts.delete`, Q-16).
- Every join and leave (add, re-add, remove, move, archive, delete) dispatches `CohortMembershipChanged` after the
  commit, one event per member, so groups, library and surveys follow.

## 4. Routes and permissions

Staff (`program.module:cohorts`, `access.gate`; writes also `throttle:cohorts-changes`, 30 a minute):

| Route | Permission | Record check |
|---|---|---|
| `GET cohorts/programs` | `cohorts.view` | programs whose cohorts the person reaches |
| `GET cohorts?program_id=&status=&search=` | `cohorts.view` | list filtered by scope (organization, programs, cohorts, own) |
| `POST cohorts` | `cohorts.create` | on the program |
| `GET cohorts/{cohort}` | `cohorts.view` | on the cohort |
| `PATCH cohorts/{cohort}` | `cohorts.edit` | on the cohort |
| `POST cohorts/{cohort}/archive` | `cohorts.edit` | on the cohort |
| `DELETE cohorts/{cohort}` | `cohorts.delete` | on the cohort |
| `GET cohorts/{cohort}/members?status=&search=` | `cohorts.view` | on the cohort |
| `GET cohorts/{cohort}/export` | `cohorts.export` | on the cohort; audited (`cohort_exported`) |
| `GET cohorts/{cohort}/candidates?search=` | `cohorts.edit` | applications that may join |
| `POST cohorts/{cohort}/members` (`application_ids`, 1 to 200) | `cohorts.edit` | on the cohort |
| `POST cohorts/{cohort}/members/{member}/remove` | `cohorts.edit` | on the cohort |
| `POST cohorts/{cohort}/members/{member}/move` | `cohorts.edit` | on both cohorts |
| `GET cohorts/{cohort}/staff` | `cohorts.view` | on the cohort |
| `GET cohorts/{cohort}/staff/options` | `cohorts.assign` | team members and custom roles to choose from |
| `POST cohorts/{cohort}/staff` (`user_id`, `role_id`) | `cohorts.assign` | engine safeguards |
| `DELETE cohorts/{cohort}/staff/{assignment}` | `cohorts.assign` | engine safeguards |

Audience (`program.module:cohorts,audience`): `GET my/cohorts` (`@personal`): the person's cohorts in organizations
where the module is on: program, cohort, dates, status, staff names (no emails), joined and left dates.

System roles (Q-16, already in `SystemRoles`): Super Admin and Admin everything; Editor view, create, edit, export,
invite, assign (not delete); Viewer view and export (D-014); Business Coach nothing.

## 5. The engine's cohort scope (approved by Q-02)

- `AssignmentService` accepts `scope_type: cohorts` with `cohort_ids` (cohorts of the organization, not deleted, the
  module on). Custom roles only (system roles stay organization-wide). `POST access/members/{user}/roles` takes
  `cohort_ids`; the answer gains `cohorts`.
- No self-escalation: for a cohort assignment the giver must hold each permission across the organization, for each of
  the cohorts, or for each cohort's program.
- `AccessEngine::can` passes a record whose cohorts meet the role's cohorts: the cohort itself, its member rows, the
  members' applications and their milestones and other records with an `application_id` or `cohort_id`
  (`Anchors::cohortIdOf`, `Anchors::cohortIdsOf`). The cohort's **program** passes for `*.view` only (its name and
  page). Program-wide lists (`programIds`, `teamProgramIds`, `onTeamOf`) do **not** gain the program, so the
  program's other applications stay hidden.
- `ProgramAccess::canViewApplication` (A2 seam, engine on only) also passes when the current route's permission
  reaches the application through a cohort, so cohort staff open their members' deal room workspaces and nothing else.
- With the module off, cohort reach is ignored everywhere (`can`, `holds`, `scopeOf`, the browser copy).
- The browser copy (`users/me` and `access/me` `access`) gains `cohorts`: permission → cohort ids, for permissions
  given for some cohorts only (like `programs`).

## 6. Notifications

In-app (and email when the person has one), never failing the request:
- participant added, moved, removed (no reason shown) → `dashboard.entrepreneur.cohorts`;
- staff member given a role for a cohort → `dashboard.programOrg.cohorts`.
Bulk adds send their notices from a queued job after the commit.

## 7. Audit actions

`cohort_created`, `cohort_updated`, `cohort_archived`, `cohort_deleted`, `cohort_member_added`,
`cohort_member_removed`, `cohort_member_moved`, `cohort_exported` (subject types `cohort`, `cohort_member`), with old
and new values. Cohort staff changes use the engine's `role_given`, `role_changed`, `role_taken` (scope
"cohorts: …").

## 8. What stays the same

Deal room routes, route names, tables, API fields and responses; the awarded-applications lists; every Phase 1 answer
for assignments of scope organization and programs. Responses only gain fields.

## 9. Labels (visible text only, D-005, Q-23)

- "Program Dealroom" / "Program Deal Room" (the organization's sidebar, page title, breadcrumbs, global search, Amari
  knowledge and guides, the emails and notices the API sends about it) → **Cohort Management** / "Usimamizi wa
  Makundi" (Swahili). The participant's own "Programs Deal Room" (entrepreneur dashboard) is the participant's
  workspace, not the organization's tool: unchanged.
- "Funding Setup" → **Funding and Mentorship Setup** / "Mipangilio ya Ufadhili na Ushauri".
- Routes, route names, i18n keys, `data-qa` ids of pages, tables and API fields keep their names. The sidebar entry's
  `data-qa` follows the label (generated from it), so Amari knowledge and e2e tests that point at it are updated.

## 10. Frontend

Cohort Management page (today's deal room list) gains tabs when the module is on: **Awardees** (today's list) and
**Cohorts** (pick a program; list, create, edit, archive, delete). Cohort detail page: members (add from the
eligible list, bulk add, remove with a reason, move, export, open the deal room workspace), staff (give a role for the
cohort, take it). Participant dashboard: **My cohorts**. i18n `cohorts` namespace (en, sw), Amari sections, vitest
flows.

## 11. Integration with other modules

`CohortDirectory` (memberUserIds, cohortIdsOf, isMember, find, cohortIdsOfProgram, cohortIdsOfApplication) and the
`CohortMembershipChanged` event are the public interface (groups, library, surveys, calendar, trainers, delegation).
Cohort staff use the engine, so delegation (Phase 9) can transfer them like any assignment.
