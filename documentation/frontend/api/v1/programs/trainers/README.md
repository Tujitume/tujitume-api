# Trainers API v1 (trainers and facilitators)

**Base URLs:** `/api/v1/trainers` (staff), `/api/v1/my/trainer` (the trainer's own side), `/api/v1/my/trainer-ratings` (participants)

The trainers module keeps an organization's **internal trainers** (team members) and **external trainers** (service provider accounts) with their profile, topics, programs and cohorts, session schedule, availability, materials, attendance, ratings, deliverables, contracts and performance. It is **off by default**: while off, every route on these pages answers `404 { errors: { code: "module_off" } }` and nothing else changes.

It is on for an organization when `TRAINERS_MODULE_ENABLED=true`, the access engine is on for the organization, and a Tujitume admin switched the module on for it (Admin › Access engine) or `PROGRAM_MODULES_ALL_ORGANIZATIONS=true`. The browser reads `access.modules` on `/users/me`, or `GET /api/v1/program-modules/me`.

| Area | Reference |
|---|---|
| The trainer list, profiles, adding and inviting, export | [Trainers](trainers.md) |
| Assignments, availability, sessions, materials | [Work](work.md) |
| Deliverables and contracts | [Deliverables and contracts](deliverables-contracts.md) |
| Ratings and performance history | [Ratings and performance](ratings-performance.md) |
| The trainer's own pages and participants' ratings | [My trainer work](my-trainer.md) |

## Two kinds of trainer

| Kind | Who | Their access |
|---|---|---|
| `internal` | An active team member, or the owner | Only their roles (Team › Roles). A trainer record adds no access. Give them a custom role such as *Trainer* with exactly the modules, actions and scope they need. |
| `external` | A Tujitume **service provider** account (user type 3) | The `my/trainer` routes only: their own profile, assignments, sessions, materials, deliverables and contracts. They are added to the organization's provider list and keep offering their services. |

## Permissions (staff)

Staff routes use the catalog module `providers`:

| Permission | Allows |
|---|---|
| `providers.view` | The list, profiles, sessions, materials, deliverables, ratings, performance |
| `providers.export` | The CSV export |
| `providers.create` | Adding a team member or a linked provider |
| `providers.invite` | Inviting an external trainer by email, sending the invitation again |
| `providers.edit` | Editing profiles and availability, materials, deliverables (accept or return), **contracts** (only this permission sees them) |
| `providers.assign` | Assigning to programs and cohorts |
| `providers.delete` | Removing a trainer, deleting a deliverable or a draft contract |

Super Admin and Admin hold all of them. Editor, Viewer and Business Coach hold `providers.view` and `providers.export`. A custom role with scope `own` reaches the trainers the person added.

## Errors

The common envelope: `{ "success": false, "message": "...", "errors": { "code": "...", "<field>": ["..."] } }`.

| `code` | Status | When |
|---|---|---|
| `module_off` | 404 | The module is off for your organization |
| `not_found` | 404 | No such record in your organization (another organization's record is always "not found") |
| `forbidden` | 403 | You lack the permission for this record (`errors.permission` names it) |
| `invalid` | 422 | A field is wrong; the field's messages are under `errors.<field>` |
| `uploads_off` | 422 | File uploads are off until the virus scanner is set up (links still work) |

**Example.** Amina (Program Manager, a custom role with `providers.*`) adds Brian, a team member, as an internal trainer and assigns him to *Youth Agri Fund*, cohort *Nakuru 2027*. She invites Wanjiru (`wanjiru@example.com`), a marketing consultant, as an external trainer. Wanjiru creates a service provider account with that email, opens the link and accepts. Amina gives her a deliverable "Session report" due Friday and an active contract "Workshop fee, 25,000 per day". Wanjiru submits the report link on Thursday; Amina accepts it. After the cohort's sessions, participants who attended rate both trainers; once three have rated, Amina sees Wanjiru's average and the comments, without names.
