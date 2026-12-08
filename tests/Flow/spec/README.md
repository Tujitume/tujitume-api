# Flow spec: how to write steps

The YAML files here drive everything: `php artisan flow:run` (the runner), the Pest flow suites, `docs/qa/FLOW_TEST_PLAN.md`
(`flow:plan`) and the Postman collection (`flow:postman`). `flow.yaml` lists the stage files in run order;
`dataset.yaml` holds the Appendix A data. Every request goes through the real HTTP stack (routes, middleware,
validation, controllers) in a fresh application, exactly like a browser or the frontend.

## A stage file

```yaml
stage: S2                 # id used by --from/--to and snapshots
title: Program setup
summary: >                # one paragraph for the plan
  ...
steps:
  - id: S2.1
    title: PO creates the program with core fields only
    actor: po             # dataset accounts key; guest = no auth; staff (guard: admin) sign in through /admin/login
    at: "D+0 10:00"       # move the flow clock first (never backwards unless clock_back: true)
    request:
      method: POST
      uri: /api/v1/programs
      json: { program_title: "{{data:program.titles.ai_assisted}}", total_amount: 5000000 }
      # or multipart: { file: "{{file:pitch_deck_APP-001}}", note: x }   (raw_multipart: true for PATCH/PUT with files)
      # or form: {...}; query: {...}; headers: {...}; ip: 10.9.9.9 (own throttle bucket); no_auth: true; token: "..."
    expect:
      status: 201                         # or [200, 201]
      json:                               # JsonPath → value or matcher
        data.status: draft
        data.id: { exists: true }
        data.items: { count: 10 }
        data.items[ref=APP-001].match_score: 90
        data.items.*.status: { each: { in: [pending, accepted] } }
      json_absent: [data.weights]         # these paths must not exist
      lacks_keys: [scoring_criteria, weight]   # no such key anywhere in the response
      body_not_contains: [cost_micros, "USD 1"] # case-insensitive substring
      db:
        - { table: programs, where: { id: "{{ref:program.id}}" }, has: { status: draft, visible: 0 } }
        - { table: program_rounds, where: { program_id: "{{ref:program.id}}" }, count: 2 }
      mail:
        - { to: po@hff.test, subject: "Program created", count: 1 }   # mails sent during this step
      mail_count: 0
      no_mail_to: [applicant01@flow.test]
    capture:                              # saved for later steps as {{ref:...}}
      program.id: data.id
      proposal.token: { path: data.share_url, regex: '~/proposal/([A-Za-z0-9]+)~' }
      invite.token: { mail: { to: po@hff.test, link: organization-invitations }, regex: '~token=([A-Za-z0-9]+)~' }
      lead.id: { db: { table: commercial_leads, where: { contact_email: po@hff.test }, column: id } }
      payment.ref: { lipr: last }         # reference the LIPR stub gave the last request of this step
    ui: "Programs › New program (wizard step 1)"     # the screen for the manual/browser test
```

Matchers: `eq ne gt gte lt lte approx(+tol) in not_in contains contains_ci not_contains starts_with ends_with regex type
count min_count max_count empty not_empty each some has_keys lacks_keys exists`. A plain value means loose equality
(`"1" == 1`, `true == 1`).

## Placeholders

`{{D+7}}` date, `{{D+7 14:30}}` date-time, `{{D+7|iso}}`, `{{now}}`, `{{ref:program.id}}` (missing → step BLOCKED),
`{{ref?:x}}` (missing → null), `{{data:applicants.APP-001.business}}`, `{{actor:po.id}}`, `{{actor:po.email}}`,
`{{file:pitch_deck_APP-001}}` (uploaded file in multipart), `{{item.ref}}` (loop item), `{{var:x}}`, `{{uniq}}`, `{{run}}`.
A value that is exactly one placeholder keeps its type (numbers, lists, files).

Loop values: `{{item.x}}` is the whole value (`due_date: "{{item.due}}"`, `actor: "{{item.key}}"`). `[item.x]` works only
*inside* another placeholder: `{{ref:app.[item.ref].id}}`, `{{data:checkpoints.[item.key].title}}`. A bare `"[item.due]"` is
sent as that literal text. Capture names may use either form: `"cp.{{item.key}}.id"` or `"app.[item.ref].id"`.

Filters: `|int |float |string |json |upper |lower |count |keys |yesno` (true → `yes`); dates also `|iso |date |time
|datetime |dmy |long` (`{{D+175|dmy}}` = the DD/MM/YYYY the API shows).

`vars: { name: json.path }` keeps a value of this response for the next steps as `{{var:name}}` (not saved in refs, so not
kept in a snapshot).

## Loops

```yaml
  - id: S3.5
    title: Applicant {{item.ref}} applies
    each: data:applicants            # a dataset map/list, or ref:some.list
    where: { r1: { ne: knocked_out } }
    steps:
      - { id: login, actor: "{{item.account}}", do: login }
      - id: submit
        actor: "{{item.account}}"
        request: { method: POST, uri: "/api/v1/programs/{{ref:program.id}}/apply", json: {...} }
        expect: { status: 201 }
        capture: { "app.[item.ref].id": data.id }
```

- `each:` takes a dataset path, `ref:` list or an inline list. Plain values become `{value: …}` (`{{item.value}}`).
- `steps:` only runs inside a loop: a step with `steps:` and no `each:` is rejected when the spec loads (it used to pass
  without running anything). Write separate steps instead.

## Expectations worth knowing

- `status: [200, 201]` accepts any of the list.
- `exists: true` means present **and not null**; `exists: false` means absent.
- `mail:` looks at the mails sent during this step; add `any: true` to search every mail of the run (for mails a
  callback or earlier step sent).

## Actions (`do:`)

| do | arguments | result (`expect.out`, `capture: {out: ...}`) |
|---|---|---|
| `clock.set` | `to: D+38` | `now` |
| `clock.advance` | `by: +2h` | `now` |
| `artisan` | `command`, `args` | `exit_code`, `output` |
| `lipr.callback` | `path`, `reference`, `outcome` (success/failed/timeout), `duplicate`, `all`, `tamper` | `status`, `statuses`, `reference`, `references`, `callbacks` |

`lipr.callback` answers the latest unanswered stub request; `path` narrows it to requests whose callback URL path
contains that text (`/lipr-callback/disbursement-escrow`), `reference` picks one request, `all: true` answers every
unanswered match oldest first, `duplicate: true` sends the same answer twice (idempotency), `tamper: true` breaks the
signature (expect 403).
| `php` | `call: Tests\Flow\Hooks\X::method`, `args` | whatever the hook returns |
| `login` | (actor) | `token` |
| `config` | `set: { commercial.single_admin: false }` | applies to every following request (storage/flow/config.json) |
| `mail.clear`, `snapshot` (`name`), `assert` (only `expect.db`/`expect.mail`) | | |

PHP hooks (`tests/Flow/Hooks/*.php`) are only for setup that has no API (platform staff accounts, KYC approval
by a platform admin, seeding reference data). Never use a hook to do what a user does through the app.

## Shared refs (names other stages rely on)

`lead.id`, `proposal.id`, `proposal.token`, `contract.id`, `invoice.first.id`, `org.id`, `workspace.id`,
`program.id`, `program.wallet.id`, `round.R1.id`, `round.R2.id`, `question.R1.Q-R1-01.id` … `question.R2.Q-R2-05.id`,
`app.APP-001.id` (application ids, one per applicant ref; `app.APP-001.uid`), `ai_review.APP-001.id` (AI review),
`ms.APP-001.M1.id` (M2, M3), `supplier.S1.id`, `supplier.S2.id`, `cp.CP1.id` (CP2, CP3), `sub.CP1.id`,
`visit.id`, `visit.order.id`, `order.rev_a.id` (reviewer orders), `completion.M1.id`, `ver.M1.mprv.id`, `disb.M1.id`. All of them are in `tests/Fixtures/.generated/refs.json`.

## When the code and the design disagree

The design (`docs/qa` spec) is the expectation; the code decides what happens. For a difference:

1. Keep the design expectation in the step and add `finding: F-0NN`. The run reports it as **KNOWN** (not a new FAIL).
   Never weaken an assertion to make it pass. Never change product code to make it pass.
2. Add a step right after it that asserts what the code really does today (id `S2.9a`), so a later change is noticed.
3. If the flow cannot continue, add the shortest workaround step (id `S2.9w`) and say so in its title.
4. Write the finding (id, severity, category, steps to reproduce, expected, actual, file:line) in docs/qa/findings/.

Categories: BUG, SECURITY, DATA, SPEC-GAP (code works but differs from the design), DOC-MISMATCH, TEST-ISSUE, UX, PERF.
Severity: Critical = S1 blocker (money/data loss, security), High = S2 major (flow blocked), Medium = S3 minor (wrong result
with a workaround), Low = S4 cosmetic. Write it in `docs/qa/findings/Sxx_*.md`; `php artisan flow:findings --env=flow` rebuilds
`docs/qa/FINDINGS.md` and fails if a `finding:` id in the spec has no write-up.
