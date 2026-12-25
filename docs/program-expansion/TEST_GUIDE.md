# Test guide: all phases

Short checks to confirm each phase works. Do the phases in order. Each step says what to do; **→** is what you
should see.

## Before you start (once)

1. **Server `.env`**, then run `php artisan config:cache`:

   ```
   ACCESS_ENGINE_ENABLED=true
   APPROVALS_MODULE_ENABLED=true
   COHORTS_MODULE_ENABLED=true
   CALENDAR_MODULE_ENABLED=true
   TRAINERS_MODULE_ENABLED=true
   LIBRARY_MODULE_ENABLED=true
   GROUPS_MODULE_ENABLED=true
   SURVEYS_MODULE_ENABLED=true
   DELEGATION_MODULE_ENABLED=true
   GOVERNANCE_MODULE_ENABLED=true
   MEETINGS_MODULE_ENABLED=true
   MENTORSHIP_MODULE_ENABLED=true
   ```

   - File uploads (Library, Groups, Trainers) also need ClamAV: `FILE_SCANNER=clamd` and
     `CLAMD_SOCKET=/var/run/clamav/clamd.ctl`. Without them, uploads say "uploads are off"; links and text still work.
   - Cron must run `php artisan schedule:run` every minute (reminders and scheduled steps).
2. **Seed:** `php artisan db:seed --class=AccessTestSeeder`. This creates:
   - **Green Farms Foundation**: everything switched on, owner Wanjiru (use a real inbox for her email);
   - two programs, **Youth Agri Fund** and **Women in Trade**, with 3 applications each;
   - **Blue Sky Trust**: everything off, owner Baraka.
3. **Invite** (as Wanjiru, Team → User Management): Kamau as **Super Admin**, Achieng as **Editor** (then give her the
   extra role **Admin**), Faith as **Viewer**. Gmail `+` addresses work, for example `you+kamau@gmail.com`.
4. **One participant, Juma:**
   - sign up as an entrepreneur (`you+juma@gmail.com`) and apply to Youth Agri Fund;
   - as Wanjiru, open Round 1's applications and **Advance** Juma, Amina and Brian. It is the only round, so they
     become **Approved**.
5. Use one browser per person (for example Chrome, Incognito, Edge and Firefox).

| Who | Plays |
|---|---|
| Wanjiru | owner of Green Farms |
| Kamau | Super Admin |
| Achieng | Admin |
| Faith | the team member whose role we change |
| Juma | participant |
| Baraka | owner of Blue Sky Trust, where everything is off: use it to compare |

**Check in every phase:**
- Baraka sees none of the new pages: with everything off, the app works as before.
- Every change is in **Team → Audit trail**, with old and new values.
- Switched to Kiswahili, the new pages are translated.

---

## Phase 1: Team access (roles and permissions)
1. Wanjiru: Team → Roles and permissions → open **Editor** → no Edit or Delete (system roles are locked). **Clone**
   makes an editable copy.
2. Wanjiru: **New role** "Program Manager" (programs.view; applications view, edit, reject) → give it to Faith for
   **Youth Agri Fund only** → Faith can reject in Youth Agri Fund; Women in Trade is read only.
3. While Faith has the page open, Wanjiru takes the role away → Faith's menu changes without a reload. Give it back.
4. Achieng edits her own roles → "You cannot change your own access".
5. Achieng makes a role with `wallet.withdraw` → refused (she does not hold it).
6. Achieng changes Kamau's roles → refused. Kamau changes Wanjiru → refused (the owner is protected).

Removing Faith and moving ownership come at the end ("Last checks"), because they end the setup.

## Phase 2: Approvals
1. Wanjiru: Settings → **Approval templates** → New → action **library.publish**, 1 step, approver Kamau → activate.
2. Achieng: Library → Manage library → New item, a link "KRA iTax portal", shared with Youth Agri Fund participants →
   **Publish** → "Sent for approval".
3. Kamau: **Approvals → Waiting for me** → open it → **Approve** → the item is live, and Achieng is told.
4. Achieng sends another item; Kamau presses **Return** with a comment → back to draft with the comment. Achieng
   sends it again.
5. Kamau sends an item himself and tries to approve it → "You cannot decide on your own request".
6. Deactivate the template when done, so the next phases publish at once.

## Phase 3: Cohorts
1. Wanjiru: Youth Agri Fund → **Cohorts** → New cohort "Nakuru 2027" (dates, capacity 10).
2. Add participants → only approved applications are offered → add Juma, Amina and Brian.
3. Juma: **My cohorts** → he sees Nakuru 2027.
4. Remove Brian with a reason → he is gone, and it is in the audit trail.
5. **Export** → a CSV of the members.
6. Staff tab: give Faith a role for this cohort → she sees only this cohort.

## Phase 4: Calendar
1. Wanjiru: **Calendar** → "+" on today → "Cash flow clinic", starting in 30 minutes, 1 hour, in person at
   "iHub Nairobi", invite cohort Nakuru 2027, facilitator Faith → **Save and publish** → Juma gets an email with a
   calendar file.
2. Make a second session at the same place and time → a clash warning. Tick "Save anyway" and give a reason → it
   saves.
3. **Reschedule** the second session → its invitees get an update email.
4. Open the first session → **Show QR**. Juma opens the link while signed in → he is **Present** (Late if more than 10
   minutes after the start).
5. **Register**: mark the others → **Complete** → anyone not marked becomes Absent.
6. **Attendance report** tab → numbers per session and per person; Export gives a CSV.
7. Juma: **My sessions** → the session, his attendance and "Add to calendar".
8. Cancel a session with a reason → invitees get a cancellation email.

## Phase 5: Trainers
1. Achieng: Team → **Trainers** → Add trainer → Team member → Faith, expertise "Bookkeeping" → Faith is a trainer;
   her access does not change.
2. (Optional, external) Invite the email of a service provider account (sign one up as `you+trainer@gmail.com`) →
   they press Accept on their **Trainer work** page.
3. Assign the trainer to Youth Agri Fund, cohort Nakuru 2027, as lead → the trainer is told.
4. Availability: Monday 09:00–12:00 → saves; an overlapping slot is refused.
5. Deliverable "Session report" with a due date → the trainer submits a link → staff send it back with a comment →
   the trainer submits again → **Accept**.
6. Contract (fee per session) → the trainer sees it once it is not a draft. A Viewer never sees amounts.
7. Juma rates the facilitator from My sessions → Past. Staff see averages only from 3 ratings.

## Phase 6: Library
1. Achieng: Library → Manage library → New: link "KRA iTax portal", **Required reading**, ask for an acknowledgement,
   audience cohort Nakuru 2027 → **Publish**.
2. Juma: **Library** → the item is on top and in his Pending tasks → open it → **I have read and understood** → it shows
   Acknowledged and leaves Pending tasks.
3. Revoke one person from the item → it is gone for them at once. Undo it → it is back.
4. Turn **Allow download** off → the viewer has no download button.
5. Publish with a future date → **Scheduled**; it goes live within 5 minutes of that time.
6. **Analytics** → reached, opened, acknowledged, who is still waiting; Export gives a CSV.
7. With ClamAV: upload a PDF → it is usable after the scan. Upload a new file → version 2 at the same link. The EICAR
   test file is blocked and the uploader is told.

## Phase 7: Groups (messages and files)
1. Wanjiru: Messages → Groups → Settings → turn automatic channels on → **Sync channels** → channels "Nakuru 2027"
   and "Youth Agri Fund" appear, with Juma in them.
2. Achieng: **New group** "Founders" with Juma and Faith → both are told. Baraka cannot be added (he is not connected to Green Farms).
3. Post a message; Juma replies in its thread → "1 reply". **@Juma** → he is notified.
4. Juma mutes the group for 1 day → a normal post does not notify him; an @mention still does.
5. Set posting to announcements only → only owners and moderators can post.
6. With ClamAV: send a PDF → others open it after the scan.
7. Remove Juma from the cohort → he is out of its channel at once.

## Phase 8: Surveys
1. Achieng: Surveys → Manage surveys → New "Mid-program check-in" in Youth Agri Fund → add a rating, a choice and a
   text question → For: cohort Nakuru 2027 → When: when I publish → Required → **Publish**.
2. Juma: a notice and an email → **My surveys** → To answer → "Save and finish later" → come back → Send.
3. Staff: **Results** → Juma's answers; Export gives a CSV.
4. Try to add a question now → refused (only wording can change once someone has answered).
5. Make an **anonymous** survey, answered by 1 person → results stay hidden until 5 people answer.
6. **Templates** → save as template → "Make a survey from it" → a copy with the same questions.
7. Trigger "After each training session" → complete a calendar session → its attendees are asked.

## Phase 9: Delegation and audit governance
1. Achieng: Team → **Delegations** → New delegation → Faith, temporary, from now to tomorrow, role Admin → Faith gets
   a notice and a pending task.
2. Faith presses **Accept** → she can do Admin things now; Achieng still can too.
3. Achieng presses **Take back** → Faith loses it at once.
4. Kamau opens New delegation → Super Admin is never offered.
5. A delegation with a short end time ends by itself within 5 minutes of that time.
6. Team → **Audit trail** → filter Module = Delegations → **Export** → the file lists every step, and the export itself
   appears in the trail.
7. Team → **Audit governance** → retention is 7 years. Lowering it asks for a confirmation.

## Phase 10A: Role status, profiles, duplicate, calendar filter
1. Wanjiru deactivates "Program Manager" → Faith loses its access at once and is told; nobody can be given it.
   **Activate** → her access is back.
2. Add a required **List** field "Topics" to the role → Faith: Settings → Profile → **Team profile** → "1 field to
   complete" → she fills it in → Wanjiru sees it in Faith's **About** section.
3. Role "Creator" with `programs.create` but not `programs.duplicate`, given to Faith → she can create a program but
   sees no Duplicate.
4. Calendar → the **cohort** filter (shown when the program has cohorts) → pick Nakuru 2027 → only its sessions.

## Phase 10B: Meetings
1. Wanjiru opens a chat with Juma → **Schedule meeting** → 1 hour, online → a meeting card appears in the chat. Juma
   gets a notice and an email, then presses **Accept** on the card.
2. Only slots where the whole hour fits are offered.
3. Wanjiru moves the meeting → both are told. A time in the past is refused.
4. **Add to Calendar** → the file has the real length.
5. After the start: mark Juma **Missed** → he is told.
6. Cancel another meeting with a reason → everyone sees the reason.
7. Faith as a Viewer cannot book a meeting for the organization.

## Phase 10C: Funding and Mentorship Setup
Needs Juma's application awarded, and a Business Coach on one of the program's rounds (for example Faith as a
Business Coach reviewer on Round 1).
1. The coach sets **Office Hours** with a meeting link.
2. Wanjiru: Juma's application → **Funding and Mentorship Setup** → **Add Funding Milestone** "Buy tools" (KES 50,000)
   → **Add Mentorship Milestone** "Bookkeeping coaching" (coach Faith, 2 sessions, 60 minutes, online, KES 1,500 per
   session, one question) → set **The awardee chooses** → send the plan.
3. Juma: Funding plan → **Take the mentorship** → confirm → "Buy tools" is set aside. Wanjiru activates the plan.
4. Juma books 2 sessions at the coach's free times. With no Office Hours he reads "Your coach has no free times yet".
5. The coach, in Business Coach → **Mentorship**, marks each session **Attended** after it starts. A Missed session
   frees a place to book again.
6. At "2 of 2 sessions done", Juma answers the question and sends it.
7. Wanjiru presses **Approve** → the milestone is approved, and the coach gets an order of KES 3,000 in Orders &
   Payments. With no money in the program wallet it waits as unpaid; **Pay the coach again** retries.

## Phase 10D: Site visits online
Needs an awarded application in monitoring with a checkpoint, and a visit officer.
1. Wanjiru assigns the checkpoint's site visit as **Online**: a date, 10:00, 1 hour, Africa/Nairobi, no link → sends
   the checkpoint.
2. The business gets an email with the time and "the officer will add the link soon". Both see it in Meetings.
3. The officer presses **Set link** → the business is told and gets **Join meeting**.
4. Wanjiru presses **Reschedule** → both are told.
5. The officer hands in the report → no GPS is asked for.
6. **Cancel visit** with a reason → the officer's order ends and the meeting is cancelled.

---

## Last checks (they remove Faith and move ownership)
1. Achieng **deactivates** Faith → Faith's browser signs out at once. "Forgot password" does not bring her back.
2. Achieng **offboards** Faith (type her name) → her programs, sessions and open reviews are handed over or released.
3. Wanjiru → **Transfer ownership** → Achieng is not offered (only an active Super Admin can receive) → choose Kamau →
   password and the emailed code → Kamau accepts → Kamau is the owner and Wanjiru is a Super Admin.

The full Phase 1 list (24 cases) is in [PHASE1_GUIDE.md](PHASE1_GUIDE.md), section 3.
