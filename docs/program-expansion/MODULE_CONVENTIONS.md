# Program expansion: how every module is built (Phases 2 to 9)

Read this before writing a module. Phase 1 (the access engine, `app/Modules/Access`) is the model to copy: its
controllers, tests (`tests/Feature/Access`) and docs (`documentation/frontend/api/v1/programs/access/`).
The guide's text is in the user's file `tujitume-new-implementation-guide.md`; the plan is in DISCOVERY.md, the
answers in QUESTIONS.md and DECISIONS.md (D-001 to D-035 apply to every module).

## 1. Hard rules

- The word "grant" never appears in new code, routes, docs, tests or UI strings (D-004). Use "program", "funding".
  Existing names that contain it stay (`dashboard.grantOrg.*`, the `grant` i18n namespace): use their `programOrg` /
  `program` aliases in new code.
- Backward compatible: migrations are additive and reversible (`down()` drops only what `up()` added); existing
  routes, responses and tests keep working; responses only gain fields. Existing behavior changes only behind the
  module's switch. If a change to existing behavior, role mapping or core authorization is unavoidable, stop and
  write it in your report as a Gate 3 item instead of doing it.
- PHP 8.1 on the server (D-003): no readonly classes or properties, no enums with interface constants in traits, no DNF
  types, no `true`/`false`/`null` standalone types, no `bc*`, no `mb_*` functions (the server has no mbstring: use
  `Illuminate\Support\Str`, which has a fallback, or plain `strlen`/`substr` on ASCII).
- SQL runs on SQLite (tests) and MySQL 8 (server) (D-007): no MySQL-only JSON queries; lists of ids go in plain rows.
- Every module is off by default (`config/program_modules.php`) and needs the access engine on (section 2).
- Tenant isolation everywhere: every query is limited to the person's organization; another organization's record
  answers **404**, never 403 and never its data.
- Audit every change with old and new values (section 5). Never log secrets, codes, tokens, passwords, file contents
  or personal answers in logs or audit values.
- Notify the people a change concerns (section 6).
- Safeguards: no self-approval where required, nobody gives what they do not hold, the owner and Super Admins are
  protected as in Phase 1, permission changes invalidate caches at once (`Versions::bump` / `Revocation::refresh`).
- Files: authorized download only (a checked controller, or short-lived signed links), type and size limits, virus
  scanning (Q-17: ClamAV; until a scanner is configured, uploads in the new modules are refused), rate limits.
- Never run `git commit`, `git push` or `php artisan migrate` on any database but the tests' in-memory one.
- Extras the guide did not ask for go in DISCOVERY.md section 7 as proposals, not in code.

## 2. The module switch

`App\Modules\Access\Modules` (keys: `approvals`, `cohorts`, `calendar`, `trainers`, `library`, `groups`, `surveys`,
`delegation`, `governance`). A module is on for an organization when its platform switch is on, the access engine is
on for the organization and a platform admin switched the module on (Admin › Access engine) or `all_organizations`.

- `Modules::onFor($user, 'library')`: on for the person's organization (staff).
- `Modules::on('library', $organizationId)`: on for that organization (use it for records shown to outsiders).
- `Modules::platformOn('library')`: on somewhere.
- The browser: `access.modules` on `/users/me` and `/access/me`; `GET /api/v1/program-modules/me` for everyone
  (`platform`, `organization`).

## 3. API skeleton

```
app/Modules/<Name>/<Name>ServiceProvider.php     registered in config/app.php after AccessServiceProvider
app/Modules/<Name>/route_permissions.php         'METHOD uri' => 'module.action' | '@category'
app/Modules/<Name>/Http/Controllers/...          extend App\Modules\Access\Http\Controllers\AccessController
app/Modules/<Name>/Models, Services, Jobs, Support
routes/api/<module>.php                          loaded by the provider (loadRoutesFrom)
database/migrations/2026_12_23_<nnnnnn>_*.php    prefix numbers per module (section 9)
config/<module>_module.php                       only if the module needs its own settings
```

Provider `boot()`:
```php
RouteMap::extend(require __DIR__.'/route_permissions.php');
AccessAudit::register(['approval_submitted', 'approval_decided', ...]);
RateLimiter::for('<module>-changes', fn (Request $r) => Limit::perMinute(30)->by('<module>-changes:'.($r->user()?->id ?: $r->ip())));
$this->loadRoutesFrom(base_path('routes/api/<module>.php'));
```

Routes:
```php
// Staff of the organization
Route::middleware(['api', 'auth:sanctum', 'extend-token', 'throttle:api', 'format.dates', 'program.module:library', 'access.gate'])
    ->prefix('api/v1/library')->group(function () { ... writes also get 'throttle:library-changes' });
// People the organization shares with (participants, coaches, external trainers): only the platform switch is checked
Route::middleware(['api', 'auth:sanctum', 'extend-token', 'throttle:api', 'format.dates', 'program.module:library,audience', 'access.gate'])
    ->prefix('api/v1/my/library')->group(...);
```

- **Every route behind `program.module` must be in `route_permissions.php`**, or it is refused (`unmapped`) and
  `tests/Feature/Access/RouteRegressionTest` fails. Map staff routes to a catalog permission (`Catalog::GRID`; the
  permissions for every module already exist, and the system roles already hold them per Q-16, see
  `SystemRoles`). Map audience routes to `@personal` (the person's own things) or `@assignee` (work given to them by
  name), and check the person in the controller.
- `access.gate` checks the route's permission; the controller checks it again on the record:
  `AccessEngine::can($user, 'library.edit', $record)` (organization, the role's programs/cohorts, assigned, own),
  and lists filter with `AccessEngine::scopeOf($user, 'library.view')` / `programIds()`. Records must expose
  `organization_id` (and `program_id`, `created_by` where they have them) so `Anchors` can place them.
- Controllers never extend `App\Http\Controllers\Controller` (its constructor makes an outbound currency call).
  `AccessController` gives `organizationId()`, `need()`, `member()`, `ok()`.
- Responses: `ApiResponseResource::success($message, $data, $status)`; errors throw
  `App\Modules\Access\AccessRefused($message, $code, $status, $details)`, which renders
  `{success:false, message, errors:{code, <field>:[...]}}`. Validation: `$request->validate()` (Laravel's 422).
- Lists: `{ items: [...] }`, or the list contract (`ApiContract`, `ListQuery`, see `OrganizationAuditLogController`)
  when the page needs search, filters, sort, paging, stats and export.
- Statuses: every status value a record can have goes in `config/status.php` (a test checks it).

## 4. Permissions and scopes

- Permission names are `module.action`; scopes `organization`, `assignment` (follows the role assignment: the whole
  organization, or its programs / cohorts), `assigned`, `own`.
- Q-16: Super Admin and Admin hold everything; Editor creates, edits, publishes, approves, rejects, assigns and
  invites in Library, Surveys, Calendar, Group messaging and Cohorts (not delete); Viewer views; Business Coach has
  no staff permissions in the new modules (they see what is shared with them as an audience member). Only Super
  Admin and Admin manage `roles`, `approvals` and `delegation`.
- Custom roles (Trainer, M&E Officer, Finance Approver...) are made by the organization; your module only checks
  permissions, never role names.

## 5. Audit

```php
AccessAudit::log($organizationId, $actor, 'library_published', 'library_item', $item->id, $item->title, [
    'status' => ['old' => 'draft', 'new' => 'published'],
]);
```
- Register every action name in the provider (`AccessAudit::register`). Subject types are snake_case
  (`approval_request`, `cohort_member`...).
- The audit page labels them from the app: add `auditLog.actions.<action>` and `auditLog.types.<subject_type>` to
  `src/i18n/locales/en/app.json` and `sw/app.json` in the frontend.
- Old values are captured before the update.

## 6. Notifications and tasks

- In-app (with broadcast): `(new App\Service\Notification\NotificationService())->create($toUserId, $fromUserId,
  $text, '<route name>', '<type>')`. The route name must exist in the frontend's `src/routes/r.js`
  (`dashboard.programOrg.<page>`; `check:notification-links` fails otherwise). Wrap it in try/catch +
  `ErrorLogService::report` so a notice never fails the request.
- Email: `app(App\Service\Notification\EmailService::class)->send($subject, '<view>', $data, $email)` with a view under
  `resources/views/...` (copy `organization.ownership_transfer_invite`).
- Pending-task inbox: `App\Service\Pending\PendingTasks` scenarios (A7) for work waiting on a person (approvals, acceptances).
- Reminders and escalations: a console command or job scheduled in `app/Console/Kernel.php`, idempotent.

## 7. Tests (Pest, `tests/Feature/<Module>/`)

- Extend `Tests\Feature\Access\AccessTestCase` (the fixture organization with the engine on, its owner, a program, a
  round, an application, an applicant, a reviewer). Switch your module on with `$this->moduleOn('<key>')`.
  Helpers: `member('editor'|'viewer'|'super_admin'|'internal_reviewer')`, `otherOrganization()`,
  `customRole([perm => scope], 'Name')`, `systemRole('admin')`.
- Cover: 401 guest; 404 module off and engine off; 403 without the permission; 404 another organization's record;
  422 validation and each safeguard; scope (a custom role given for one program sees only it); audit rows (action,
  old and new values); cache invalidation where access changes (`Event::fake([AccessChanged::class])` is on); the
  system roles per Q-16; notifications written.
- Run one file at a time (Windows):
  ```
  export PHP_INI_SCAN_DIR=";C:/Users/LOQ/AppData/Local/Temp/claude/s/436629376241/scratchpad/ini"
  TEST_TOKEN=<module> php -d memory_limit=-1 vendor/bin/pest --colors=never tests/Feature/<Module>/XTest.php < /dev/null
  ```
  `TEST_TOKEN` keeps faked disks apart from other runs. Also run `tests/Feature/Access/RouteRegressionTest.php`.
- PHP 8.1 check of your test files:
  ```
  /c/xampp/php/php.exe -n -c "C:/Users/LOQ/AppData/Local/Temp/claude/s/436629376241/scratchpad/php81/nomb.ini" vendor/bin/pest --colors=never --compact --bootstrap=C:/Users/LOQ/AppData/Local/Temp/claude/s/436629376241/scratchpad/php81/boot81.php <files> < /dev/null
  ```

## 8. Docs and reports

- API reference: `documentation/frontend/api/v1/programs/<module>/README.md` plus one file per resource, in the
  style of `access/*.md` (endpoint table with who/needs, fields table, a real JSON example, errors table with
  `code` and status, one easy worked example). Add one row to `documentation/frontend/api/v1/programs/README.md`.
  Response examples: dates come out in the account's format (`22/12/2026 19:28:17`).
- `docs/program-expansion/PHASE<N>_DESIGN.md` (tables, rules, routes, permissions, flags, what stays the same) before
  coding, and `PHASE<N>_REPORT.md` at the end: what was built and how it works, with an easy example per feature,
  tests and their counts, open items.
- Small assumptions: append rows to `DECISIONS.md` under a "Phase N" heading (next free D-number at the time;
  append only).

## 9. Working beside other modules (several are built at the same time)

- Your own folders only: `app/Modules/<Name>`, `routes/api/<module>.php`, your migrations, `tests/Feature/<Module>`,
  your docs, your frontend folders.
- Migration file prefixes: approvals `2026_12_23_1000xx`, cohorts `2026_12_23_2000xx`, calendar `2026_12_23_3000xx`,
  trainers `2026_12_23_4000xx`, library `2026_12_23_5000xx`, groups `2026_12_23_6000xx`, surveys `2026_12_23_7000xx`,
  delegation and governance `2026_12_23_8000xx`, shared files `2026_12_23_0500xx`.
- Shared files: change them only with small, targeted edits (re-read just before editing; never rewrite the file):
  `config/app.php`, `config/status.php`, `app/Console/Kernel.php`, `documentation/frontend/api/v1/programs/README.md`,
  `docs/program-expansion/DECISIONS.md`, and in the frontend `src/routes/paths.js`, `src/routes/r.js`,
  `src/routes/index.jsx`, `src/routes/pages/*.js`, the sidebars, `src/i18n/locales/*/app.json`,
  `scripts/notification-link-routes.json`.
- Do not change another module's code. If you need something from it, use its public service and say so in your
  report; if it does not exist yet, write the smallest interface you need in your own module.
- Broken code in a shared place breaks everyone's tests: run your tests right after each change.

## 10. Frontend (`d:\Projects\Tujitume Split\tujitume-frontend`)

Read `AGENTS.md` first. Then:
- Requests in `src/api/<module>/index.js` (axiosClient); state in a zustand store `src/store/<module>/index.js`.
  Pages call the store, never `src/api` (`check:architecture`).
- Pages in `src/pages/dashboard/program-org/<module>/` (staff) and the audience pages in the participant, coach and
  service provider dashboards. Route: a path constant `DASHBOARD_PROGRAM_ORG_<X>` in `paths.js`, the name
  `dashboard.programOrg.<x>` in `r.js`, a lazy page in `src/routes/pages/programOrg.js`, the `<Route>` in
  `src/routes/index.jsx`. Links always use `r({ name, params })`.
- Access: `useAccess()` (`src/hooks/useAccess.js`): `enabled`, `can(permission, programId?)`, `moduleOn(key)`.
  Sidebar items take `module: '<key>'` and `permission: '<module.view>'` and hide themselves when off or not held.
  Guard the page too (`RequireModule`): module off shows "not found", no permission shows `NoAccess`.
- Text: i18n only, English and real Swahili, in the module's namespace `src/i18n/locales/{en,sw}/modules/<key>.json`
  (namespace `<key>`, already loaded on every dashboard page). Keys must match in both files (`check:locales`).
  No hard-coded text (`check:i18n`, `check:translations`), no hard-coded currency (`check:currency`).
- UI kit only (`src/components/ui`, list parts in `src/components/dashboard/list`), theme tokens (`text-ink`,
  `bg-surface`, `border-line`, `text-status-*`), overlays in the URL (`useUrlOverlay`), `data-qa` ids on the page
  root and every control a test or Amari points to. States: loading (`loading={loading && !data}`), empty
  (`StateDisplay.Empty`), error, forbidden.
- Amari: one knowledge section per feature in `src/amari/assistant/appKnowledge/sections/<area>/<name>.js`
  (see its README; max 6 KB). Do not run `amari:index` or `amari:review`: they write shared generated files; the
  integrator runs them at the end.
- Tests: vitest flow tests in `tests/flows/<module>*.test.jsx` (copy an existing one's setup). Check your own files:
  `npx eslint <files>`, `node scripts/i18n-check.js --file <file>`, `node scripts/check-locale-parity.js`,
  `node scripts/architecture-check.js`, `npx vitest run <test files> --configLoader runner`. Do not run the build.
