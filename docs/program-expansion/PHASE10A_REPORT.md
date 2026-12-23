# Phase 10A report: access additions (role status, profiles, configure and duplicate) and the calendar cohort filter

Everything here sits behind the access engine (`ACCESS_ENGINE_ENABLED`, switched on per organization). The calendar
cohort filter sits behind the `calendar` module. While they are off, nothing changes: the new routes answer 404, the
Team page, Settings and the roles page look exactly as before, and the old route checks answer as before.

The design is in [PHASE10_DESIGN.md](PHASE10_DESIGN.md) (section 10A). The API docs are in
`documentation/frontend/api/v1/programs/access/` (new: `profiles.md`; changed: `README.md`, `roles.md`,
`structure.md`, `member-roles.md`).

## Easy example

Amina owns a program organization. She has a custom role **Trainer** that four people hold.

1. She opens **Team → Roles and permissions**, clicks Trainer and adds a required **List** field "Topics".
   Each trainer now sees "1 field to complete" in their profile. Nothing is blocked.
2. Otieno, a trainer, opens **Settings → Profile → Team profile**, writes a short biography, adds the expertise tags
   "Agri finance" and "Mentoring", types two topics and saves. His profile is complete.
3. The training season ends. Amina chooses **Deactivate** on Trainer and confirms. The four trainers keep the role but
   it gives nothing at once (their open browsers refresh), and they are told. Nobody can be given Trainer, and nobody
   can delegate it, until she activates it again. When she does, the four get the access back at once.

## What was built

### Role status
- `access_roles.status`: `active` (default) or `inactive`. System roles are always active.
- The engine skips an inactive role, both as an extra role and when it comes through a role source (delegation).
- An inactive role cannot be given (`422 role_inactive`), delegated or handed over (`422 role_inactive`), and a request
  sent before it was switched off cannot be accepted (`422 role_inactive`).
- `PATCH access/roles/{role}/status` (`roles.edit`). Same safeguards as editing a role, plus: system roles `422 locked`;
  only the owner or a Super Admin switches a role a Super Admin holds (`403 super_admin_protected`); activating needs
  the person to hold the role's permissions (`403 self_escalation`).
- Every holder, direct or through a delegation, is refreshed (version bump + `AccessChanged`) and notified (link
  `dashboard.programOrg.settings`). Audited as `role_status_changed` (old/new status, number of holders).
- The role payload has `status`; `assignable` is false for an inactive role; member and Team-list extra roles carry
  `status`.

### Member profile and role profile fields
- Biography (2,000 characters) and expertise (20 tags of 60 characters) per organization and person.
- Profile fields per role (custom and system roles; for system roles the fields are the organization's own): `text`,
  `long_text`, `list`, `select`; options, required, sort. At most 20 per role. The key is made from the label and never
  changes (`key_taken` if it is used already). Values are rows (one per list item), so there are no JSON queries.
- Removing a field hides the answers and keeps them; they come back with the same key.
- A required empty field is listed in `to_complete`; it never blocks access.
- The person edits their own profile (`GET|PATCH access/me/profile`); `team.edit` edits anyone's through
  `PATCH access/members/{user}/profile` (the member is told). Another organization's member answers 404, an ended
  member's details cannot be changed.
- The member profile response gains `biography`, `expertise`, `role_fields`, `to_complete`, `profile_complete`; the
  Team list's `access` gains `profile: { biography (140 characters), expertise (first 5), to_complete }`.
- Audited: `profile_field_created`, `profile_field_updated`, `profile_field_deleted`, `profile_updated` (old/new;
  biography shortened).

### Configure and duplicate route moves
Eleven routes moved (the design list, plus the email template reset route):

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

System roles hold the new permission wherever they held the old one, so RouteRegressionTest is unchanged (its
existing note "Editor gains DELETE email-templates/{event}" still holds). Only custom roles see a difference.

Looked at and not moved (their module has no `configure` action in the catalog): `PUT calendar/requirements`,
`PATCH governance/settings`, `PATCH groups/settings`, `POST programs/organization-wallet/setup`,
`PATCH commercial/org/controls`, approval template activate / deactivate. Round questions, program edits and milestone
templates are content changes and stay on `edit`.

### Frontend
- Roles page: an **Inactive** badge, **Deactivate / Activate** in the row menu and the drawer (custom roles, `roles.edit`)
  with a confirmation; **Clone** now needs `roles.duplicate`. With `roles.duplicate` but not `roles.create` the copy keeps
  the source's permissions (grid locked) and goes through the clone route.
- Role drawer and role editor: a **Profile fields** section (add, edit, reorder with arrows, remove with confirmation).
- Team page: a **Profile** column (expertise or the start of the biography, "N to complete"); the member drawer gets an
  **About** section (biography, expertise tags, role fields, the "to complete" hint), editable with `team.edit` or by
  the person themself.
- Settings → Profile: a **Team profile** card for the person's own profile (engine on only).
- Calendar page: a **cohort** filter (shown when the program has cohorts) that sends `cohort_id` to `calendar/sessions`
  and `calendar/upcoming`; a cohort of another program is dropped.
- Copy survey / Use template / Start from a template need `surveys.duplicate`; the round activity control needs
  `rounds.configure`; Duplicate program needs `programs.duplicate` with the engine on (engine off: as before).
- Strings in English and Swahili; audit labels for the four new actions; Amari: new section
  `program-org/access-profiles.js`, updated `access-roles.js` and `calendar.js`.

## Routes added

| Route | Permission |
|---|---|
| `PATCH access/roles/{role}/status` | `roles.edit` |
| `GET access/roles/{role}/profile-fields` | `roles.view` |
| `POST access/roles/{role}/profile-fields` | `roles.edit` |
| `PUT access/roles/{role}/profile-fields/order` | `roles.edit` |
| `PATCH access/roles/{role}/profile-fields/{field}` | `roles.edit` |
| `DELETE access/roles/{role}/profile-fields/{field}` | `roles.edit` |
| `GET access/me/profile` | `@personal` |
| `PATCH access/me/profile` | `@personal` |

## Tables

Migration `2026_12_23_900001_add_role_status_and_member_profiles.php` (additive, reversible):
- `access_roles.status` string(20), default `active`;
- `member_profiles` (organization_id, user_id, biography, updated_by; unique `member_profiles_org_user_uq`);
- `access_role_profile_fields` (organization_id, access_role_id, key, label, type, options, required, sort,
  created_by, updated_by; unique `arpf_org_role_key_uq`);
- `member_profile_values` (organization_id, user_id, access_role_id nullable, field_key, value, sort; indexes
  `mpv_org_user_idx`, `mpv_org_role_key_idx`).

## Switches

No new switch: the access engine and the `calendar` module, as before.

## Gate 3 items

1. The eleven route moves above (custom roles now need `*.configure` / `*.duplicate`).
2. Inactive roles are refused in delegation and handover too, and an open request for one cannot be accepted.
3. Only the owner or a Super Admin can switch a role that a Super Admin holds.
4. `GET access/roles/{role}/profile-fields` needs `roles.view` (reading), not `roles.edit`; changes need `roles.edit`.
5. Changing someone's structure profile (department, job title...) now also notifies the member, like the new
   profile details.
6. With `roles.create` but not `roles.duplicate`, the Clone action is hidden (creating from scratch still works).

## Tests

See the final message to the lead for the exact counts. New API tests: `tests/Feature/Access/RoleStatusTest.php`,
`MemberProfileTest.php`, `ConfigureDuplicateRoutesTest.php`, `tests/Feature/Delegation/InactiveRoleDelegationTest.php`.
Frontend: `tests/flows/accessRoles.test.jsx`, `accessTeam.test.jsx`, `calendar.test.jsx` extended.

## Open questions

- `PUT calendar/requirements`, `PATCH governance/settings` and the wallet set-up are set-up actions, but their modules
  have no `configure` action. Add `calendar.configure` / `settings.configure` later? (left as they are)
- Settled by the lead: editing a role's permissions now pushes the refresh to everyone holding it, also through a
  delegation (`RoleService::update` uses `allHolders`), like switching it off or on.
- Should a member who left see their own team profile? Today `access/me/profile` refuses them (403 at the gate).
