# Postman / Newman

The collection is generated from the flow spec; never edit it by hand.

```bash
php artisan flow:postman --env=flow                      # writes docs/qa/postman/tujitume-flow.postman_collection.json + _environment.json
php artisan flow:reset --env=flow && php artisan flow:sandbox --stub --env=flow   # clean sandbox + LIPR stub (second terminal)
php artisan serve --env=flow --port=8001                 # the sandbox API (third terminal)
npx newman run docs/qa/postman/tujitume-flow.postman_collection.json -e docs/qa/postman/tujitume-flow.postman_environment.json --bail
```

- One folder per stage, in run order; each request has the spec's assertions (status, JSON fields, counts) as Postman
  tests and saves the ids later requests need (`ref_*` collection variables).
- Clock moves, scheduled commands and M-Pesa callbacks go through the sandbox-only routes `/api/__flow/...`; they need the
  `X-Flow-Key` header (`flow_key` in the environment = `FLOW_TEST_KEY` in `.env.flow`). These routes exist only while
  `FLOW_TEST_MODE=true`.
- Steps the API cannot express (PHP hooks, loops over captured lists, database and mail checks) are listed in the folder
  as skipped; `php artisan flow:run --env=flow` covers them.
- Newman is not a project dependency. `npx newman` downloads it on first use; install it only with the team's approval.
- Run the collection from the start: later folders use ids saved by earlier ones. To test one stage only, use
  `php artisan flow:run --env=flow --from=S7 --to=S7` (it restores the snapshot and its ids).
