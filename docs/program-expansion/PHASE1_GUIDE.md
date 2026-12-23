# Phase 1 guide: team access (what is built, who is who, how to test)

Phase 1 is guide section 1, "Org access management": who in a program organization's team can do what. Phase 10A
later added role status, member profiles and the Configure/Duplicate permissions. They belong to the same area, so
they are included here and marked **(10A)**.

Technical detail is in [PHASE1_REPORT.md](PHASE1_REPORT.md), [PHASE10A_REPORT.md](PHASE10A_REPORT.md) and
[PERMISSION_MATRIX.md](PERMISSION_MATRIX.md).

---

## 1. What is implemented

### The switch
- Everything is off until it is switched on. There are two levels:
  1. the server: `ACCESS_ENGINE_ENABLED=true`;
  2. each organization: a Tujitume platform admin switches it on in the admin panel, **Access engine**
     (`/admin/access-engine`). `ACCESS_ENGINE_ALL_ORGANIZATIONS=true` switches it on for every organization.
- While it is off for an organization, its team works exactly as before and the new pages answer "not found".
- Switching it off again is safe: extra roles are ignored and everyone is back on their old team role.

### Roles
- **Owner.** Not a role. The owner can always do everything and can never be removed or changed.
- **System roles.** These are the same for every organization, locked, and can be copied but not edited:

  | System role | In short |
  |---|---|
  | Super Admin | Everything, including team, roles and money |
  | Admin | Everything except: Super Admin changes, ownership transfer, wallet withdrawals, deleting programs |
  | Editor | Works on programs (view, create, edit, review, publish, pay milestones). Never deletes. No team management |
  | Viewer | Reads everything, changes nothing (can export what it sees) |
  | Business Coach | Only the work assigned to them (applications to score, site visits, the mentorship they coach) |

- **Custom roles.** The organization makes its own (for example "Program Manager" or "Finance Officer"):
  - start blank, or from a copy of another role;
  - tick permissions in a grid;
  - choose each permission's scope.
- **Base role and extra roles.** Each team member has one **base role** (Super Admin, Editor, Viewer or Business
  Coach, as today). On top of it they can have **extra roles** (Admin or custom), each for a chosen place:
  - the whole organization;
  - some programs;
  - some cohorts.
- **Role status (10A).** A custom role can be switched off. It then gives nothing at once, nobody can be given it,
  and switching it back on restores it.

### Permissions
- There are 147 permissions, named `module.action`. Examples: `programs.create`, `funding.pay`, `team.invite`,
  `audit.view`, `programs.duplicate`.
- Each permission is given with a scope:

  | Scope | Reaches |
  |---|---|
  | Whole organization | Everything of that kind |
  | Where the role is given | The whole organization, or only the programs or cohorts chosen when the role is given |
  | Work assigned to them | Only work given to the person by name (a coach's applications) |
  | Only their own | Only records the person created |

- Two rules always hold:
  - A permission needs its module's "view": you cannot edit what you cannot see.
  - Giving roles (`team.assign`) needs `roles.view`.
- **Configure and Duplicate (10A)** are separate permissions. "Duplicate a program" needs `programs.duplicate`, and
  round set-up needs `rounds.configure`, not just create or edit.
- Every staff route on the server has a permission. A route with no permission is refused.

### Changes work at once
- Taking a role away works on the person's **very next click**.
- Their open browser gets an "access changed" signal and redraws the menu without a reload.

### Organization structure and profiles
- **Team → Organization structure:** departments, divisions or teams, and offices or locations.
- Each member's profile has a department, division, office, job title, staff number and reporting manager. The Team
  list shows last sign-in.
- **(10A)** Each member's profile also has a **biography** and **expertise** tags.
- **(10A)** Each role can add its **own profile fields**, which its holders fill in. Example: a Trainer role adds
  "Topics".

### Offboarding
- **Offboard** first shows what the person still holds: programs they created, events, suppliers, open reviews and
  extra roles.
- You pick who takes over their programs, events and suppliers (an active member who can edit programs), give a
  reason and type their name to confirm.
- Their access ends in one step: they are signed out everywhere, and a password reset cannot bring them back.
- Their unscored reviews go back to "waiting for a Business Coach", and their extra roles are taken. Their account and
  history stay.

### Ownership transfer
- Only the owner can start it, and only to an active Super Admin.
- The owner confirms with their password and a 6-digit code sent by email. After 5 wrong tries the transfer is
  cancelled.
- The receiver accepts within 7 days. The old owner stays a Super Admin, and the plan and subscription move with the
  organization.

### Safeguards

| Safeguard | What happens |
|---|---|
| Last Super Admin cannot be removed | The organization always keeps a Super Admin. The owner counts and can never be changed |
| No self-escalation | Nobody changes their own access. You can only give permissions you hold yourself, as wide or wider |
| Admins cannot edit Super Admins | Only the owner or a Super Admin gives or takes Super Admin, or changes someone who holds it. An Admin cannot bring back a deactivated Super Admin |
| Ownership transfer confirmation | Password, emailed code (5 tries), and acceptance by the receiver |
| Immediate effect | Access is re-checked on the next request; the browser refreshes its menu |
| Sessions end on revocation | Deactivate, delete and offboard sign the person out everywhere |
| No self-approval | Approval templates, Phase 2 |

### Also
- **Audit:** every role, permission, assignment, profile, offboarding and ownership change is in the Audit trail with
  its old and new values.
- **Rate limit:** role and assignment changes are limited to 30 a minute per person.
- **Language and help:** everything is in English and Swahili, and Amari (the in-app assistant) can explain each page.

### Where it is in the app (program organization dashboard)

| Sidebar → page | What you do there |
|---|---|
| Team → User Management | Team list. A member's Edit panel has their profile, "About" (10A), base role, extra roles, Offboard. The page header has Access levels and **Transfer ownership** (owner only) |
| Team → Roles and permissions | Roles list, New role, role details (what it allows, who holds it), Clone, Activate/Deactivate (10A), Profile fields (10A) |
| Team → Organization structure | Departments, divisions, offices |
| Team → Audit trail | Every change, with old and new values |
| Settings → Profile → Team profile (10A) | Your own biography, expertise and role fields |

---

## 2. Who is who: one organization, one example

**Green Farms Foundation** runs two programs: **Youth Agri Fund** and **Women in Trade**.

| Person | Base role | Extra roles | What they do |
|---|---|---|---|
| **Wanjiru** | Owner | none | Runs the organization. Can do everything. The only one who can transfer ownership |
| **Kamau** | Super Admin | none | Wanjiru's deputy. Manages the team and roles, and can change other Super Admins |
| **Achieng** | Editor | Admin (whole organization) | Operations lead. Manages the team and roles, but cannot touch Super Admins, withdraw from the wallet, delete programs or transfer ownership |
| **Otieno** | Editor | none | Program officer. Creates and runs programs and rounds, reviews applications, pays milestones. Cannot delete anything or manage the team |
| **Faith** | Viewer | "Program Manager" (only Youth Agri Fund) | Manages applications and funding in Youth Agri Fund. Only reads Women in Trade |
| **Mary** | Viewer | "Finance Officer" (whole organization) | Sees the wallet, deposits money, pays milestones. Cannot withdraw (only the owner and Super Admins can) |
| **Njeri** | Viewer | none | Board member. Reads everything, changes nothing |
| **Peter** | Business Coach | none | Scores only the applications assigned to him. Sees nothing else of the programs |
| **Tujitume support** | (platform admin) | n/a | Switches the access engine on for Green Farms in the admin panel |

The custom roles:
- **Program Manager**, given for Youth Agri Fund only:
  - programs.view;
  - applications view, edit, approve and reject;
  - funding view, edit, approve and reject;
  - reviews view and assign;
  - monitoring view and edit.
- **Finance Officer**, given for the whole organization:
  - wallet.view and wallet.deposit;
  - funding.view and funding.pay;
  - reports.view.

Who can do what:

| Action | Wanjiru | Kamau | Achieng | Otieno | Faith | Mary | Njeri | Peter |
|---|---|---|---|---|---|---|---|---|
| Create a program | ✔ | ✔ | ✔ | ✔ | ✘ | ✘ | ✘ | ✘ |
| Delete a program | ✔ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Approve an application in Youth Agri Fund | ✔ | ✔ | ✔ | ✔ | ✔ | ✘ | ✘ | ✘ |
| Approve an application in Women in Trade | ✔ | ✔ | ✔ | ✔ | ✘ (reads only) | ✘ | ✘ | ✘ |
| Score an application | ✔ | ✔ | ✔ | ✔ | ✘ | ✘ | ✘ | only assigned ones |
| Pay a milestone | ✔ | ✔ | ✔ | ✔ | ✘ | ✔ | ✘ | ✘ |
| Withdraw from the organization wallet | ✔ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Invite a team member | ✔ | ✔ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Create a custom role | ✔ | ✔ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Give Kamau (Super Admin) another role | ✔ | ✘ (not himself) | ✘ (protected) | ✘ | ✘ | ✘ | ✘ | ✘ |
| See the Audit trail | ✔ | ✔ | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ |
| Transfer ownership | ✔ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ | ✘ |

A short story:
1. Tujitume support switches the access engine on for Green Farms.
2. Wanjiru makes the "Program Manager" role and gives it to Faith for Youth Agri Fund only.
3. Faith approves an application in Youth Agri Fund. When she opens Women in Trade, the approve buttons are not
   there, and the server would refuse the request anyway.
4. Achieng (Admin) tries to make a "Treasurer" role with wallet withdrawal. She is refused, because she does not hold
   that permission herself.
5. Achieng tries to change Kamau's roles. She is refused: only the owner or a Super Admin can change a Super Admin.
6. Otieno leaves. Achieng offboards him and moves the program he created to Kamau. Otieno's open browser signs out at
   once, and "forgot password" does not let him back in.
7. Wanjiru retires. She transfers ownership to Kamau with her password and the emailed code. Kamau accepts, and
   Wanjiru stays on as a Super Admin.
8. **(10A)** At the end of the season Wanjiru switches "Program Manager" off. Faith is back to only reading Youth Agri
   Fund, at once. Switching it on gives her access back.

---

## 3. How to test Phase 1

### Set up (once)
1. Run the migrations on the test server:
   - Phase 1: `2026_12_22_000001`, `000002` and `000003`, which also creates the system roles;
   - 10A: `2026_12_23_900001`.
2. Set `ACCESS_ENGINE_ENABLED=true` and clear the config cache.
3. In the admin panel → **Access engine**, switch on one test organization (for example Green Farms). Leave a second
   organization off, to compare.
4. In the test organization:
   - create two programs;
   - invite the people from section 2 (Kamau as Super Admin, Achieng and Otieno as Editors, Faith, Mary and Njeri as
     Viewers, Peter as an internal Business Coach);
   - make the two custom roles and give them as in the table;
   - give Achieng the Admin role;
   - as Otieno, create one program of his own, "Otieno Pilot" (used in test 14).
5. Use separate browsers or private windows for each person, so you can watch two people at once.

### Test cases
Each test: do the steps, then check the "Expect" line. Also open **Team → Audit trail** after the changes and check
each one is there with its old and new values.

| # | Test | Steps | Expect |
|---|---|---|---|
| 1 | Switch off = no change | In the organization that is off, open Team | No "Roles and permissions" or "Organization structure" items; the team works as before |
| 2 | System roles are locked | Roles and permissions → open "Editor" | No Edit or Delete; Clone works and makes an editable copy |
| 3 | Make a custom role | New role → tick `funding.pay` → Save | `funding.view` is ticked for you, with a note that Pay needs it. Untick `funding.view` and `funding.pay` goes too. Through the API, a role with only `funding.pay` is refused: "Funding.pay needs funding.view." |
| 4 | Scope "some programs" | As Faith, open Youth Agri Fund, then Women in Trade | She can approve in the first. The second is read-only, and trying it through the API answers 403 |
| 5 | Another organization | As Faith, open a role or program id from another organization (API) | 404, never its data |
| 6 | Immediate effect | Faith has Youth Agri Fund open. As Wanjiru, take her Program Manager role, then give it back | Faith's menu redraws without a reload; her next approve is refused. When it is given back, it works again (tests 20 and 21 need it) |
| 7 | No self-escalation (own access) | As Achieng, open her own Edit panel and change her roles | Refused: "You cannot change your own access" |
| 8 | No self-escalation (give more than you hold) | As Achieng, make a role with `wallet.withdraw` | Refused (`self_escalation`), naming the missing permission |
| 9 | Admins cannot edit Super Admins | As Achieng, change Kamau's roles, or deactivate him | Refused (`super_admin_protected`) |
| 10 | Admin cannot bring back a Super Admin | Deactivate Kamau as Wanjiru; then as Achieng, reactivate or re-invite him | Refused. Then reactivate him as Wanjiru (it works), for test 15 |
| 11 | The owner is protected | As Kamau, change, deactivate or offboard Wanjiru | Refused. The owner can never be changed |
| 12 | Sessions end on revocation | Otieno is signed in. As Achieng, deactivate him | His browser signs out; his old login no longer works |
| 13 | Password reset does not reactivate | Otieno uses "forgot password" after test 12 | He can set a password but stays out of the organization |
| 14 | Offboarding | As Achieng, Offboard Otieno (deactivated in test 12). Choose Faith to take over, then Kamau; type his name | The dialog lists "Otieno Pilot" and anything else he holds. Faith is refused: "Choose someone who can edit programs". With Kamau it works: Otieno Pilot is Kamau's, and Otieno's profile shows the date, reason and who did it |
| 14b | Offboarding a coach | Invite a spare Business Coach, assign them one application and do not score it. Offboard them (no receiver needed) | The application is back to "waiting for a Business Coach" |
| 15 | Ownership transfer | As Wanjiru: Team → User Management → Transfer ownership → Kamau → password → email code | A wrong code 5 times cancels it. With the right code, Kamau sees Accept. After accepting, Kamau is owner and Wanjiru is a Super Admin |
| 16 | Only to a Super Admin | Try to transfer to Achieng (Admin, not a Super Admin) | Not offered. Through the API: "Ownership can only go to an active Super Admin" |
| 17 | Business Coach sees only assigned work | Assign Peter 2 applications; as Peter, open programs and applications | Only those 2. Another application answers 403 |
| 18 | Viewer changes nothing | As Njeri, look for create, edit or delete buttons; try one through the API | No buttons; the API answers 403 |
| 19 | Organization structure | As Achieng: Organization structure → add "Finance" (department) and "Nakuru" (office); set Faith's profile to them with a job title | The Team list shows Faith's department, office and title |
| 20 | Role status (10A) | As Wanjiru, Deactivate "Program Manager" | Faith loses its access at once and is told. Nobody can be given it. Activate → access is back |
| 21 | Profiles (10A) | Add a required list field "Topics" to Program Manager; as Faith, open Settings → Profile → Team profile | She sees "1 field to complete"; she fills in bio, expertise and topics and saves; Wanjiru sees them in Faith's Edit panel |
| 22 | Configure and Duplicate (10A) | Make a role with `programs.view` and `programs.create` but not `programs.duplicate`; give it to Njeri | She can create a program, but there is no Duplicate, and the duplicate API answers 403 |
| 23 | Rate limit (optional) | Send more than 30 role changes in a minute (API) | 429 "too many requests" |
| 24 | Language | Switch the app to Swahili and open the three Team pages | Everything is translated |

### Automated tests (already green)

```bash
# API (in tujitume-api): the access tests and the password reset test
php vendor/bin/pest tests/Feature/Access tests/Feature/Auth/PasswordResetTest.php
# Frontend (in tujitume-frontend)
npx vitest run --configLoader runner tests/flows/accessRoles.test.jsx tests/flows/accessTeam.test.jsx tests/flows/accessSidebar.test.jsx
```

Last run: 84 API tests passed, including `RouteRegressionTest`. That test checks every staff route against every
system role (1,139 assertions), so nobody's access changed by accident. The same tests also pass on PHP 8.1, the
server's version. The frontend access flow tests pass too.

---

## 4. Things to know
- **Changed for everyone (approved):** a password reset no longer reactivates a deactivated, offboarded or declined
  member. It only activates a pending invitation.
- **With the engine on:**
  - an Admin cannot reactivate a deactivated Super Admin;
  - the owner, Super Admins and Admins pass the "program creator only" checks;
  - Business Coaches see only work assigned to them.
- **Still open:** a person whose only access is `team.assign` can give roles from the Roles page, but gets no member
  Edit panel on the Team page.
