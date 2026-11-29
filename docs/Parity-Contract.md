<!--
  SPDX-FileCopyrightText: 2026 Aloha Social contributors
  SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Differential parity contract

`tools/parity-contract.php` drives one fixed script of API operations against
a live Nextcloud host with this app installed and writes the canonical JSON
document defined by the core parity contract (`alohasocial.parity-contract`,
version 1). It is the Nextcloud-side counterpart of the standalone server's
`bin/parity-contract.php` (SchBenedikt/server, spec in
`docs/parity-contract.md` there): same step names, same request paths, same
normalization, same `--expect` gate — only the session differs. Two hosts
answering the same script with the same document are behaviourally equivalent
for the covered surface.

## Running it

Against a Nextcloud server with `apps/social` installed:

```shell
php tools/parity-contract.php \
  --base-url=https://cloud.example \
  --actor=alice --password='secret' \
  --label=nextcloud --nextcloud-version=35 \
  --out=/tmp/contract-nextcloud.json
```

The session steps log in through Nextcloud's own `/login` route: the runner
reads `data-requesttoken` from the login page, posts `user`/`password`/
`requesttoken` with a matching `Origin` header, and sends the token back as
the `requesttoken` header on later writes — the shape `SessionFlow::Nextcloud`
encodes in `lib/Parity/SessionFlow.php`.

`--post=ID` pins the seeded target post. Without it the runner scans the
public timeline for an `fxp-*` post not authored by the actor; that fixture
graph is a standalone-server seed (`bin/seed-fixture.php`), so on a real
host `--post` is normally required and `--partial` records the skip in
`provenance.incomplete`.

## What the document contains

- `provenance` — tool, host label, app id/version/git reference, optional
  database driver and Nextcloud version, PHP version, the pinned core
  reference (`ContractRunner::CORE_REPOSITORY`), the dataset marker, and a
  `known_limits` list naming the structural gaps below.
- `steps` — every request as `{name, method, path, status, body}` where
  `body` is the normalized JSON response (or `null` for non-JSON answers).
  The 30 steps are identical to the standalone producer: instance document,
  capabilities document, login, shell bootstrap, home/public timeline page
  1 and cursor page 2, social counts, seeded post read/replies/likes/boosts,
  post create/read/edit/history/reply, like/unlike and boost/unboost with
  the confirming collection reads, reply and post deletion with the
  confirming reads, and an anonymous timeline request that must stay 401.

The write steps clean up after themselves — the reply and the created post
are deleted before the run ends — so re-running the contract on the same
instance produces an identical document.

## Normalization

The document is only comparable because volatile values are rewritten, by
the same rules as the standalone producer:

- every `*_at` timestamp and ISO-8601-looking string becomes `<timestamp>`;
- the instance origin becomes `<origin>`;
- the two post ids the run itself creates become `{created}` and `{reply}`;
- the seeded target appears as `{seeded}` inside the steps that address it.

`provenance.created_at` and `provenance.origin` are always excluded from
`--expect` comparisons; `--ignore=a.b,c.d` adds dotted paths (`*` matches
one segment) for host-specific fields.

## The `--expect` gate and failure artifacts

```shell
php tools/parity-contract.php --base-url=… --expect=reference.json \
  --artifact-dir=/tmp/contract-artifacts
```

Exit 0 when the run matches the reference; exit 1 with a list of diverging
paths otherwise. On divergence the artifact directory receives
`expected.json`, `actual.json` and `diff.json` — the evidence bundle for a
parity bug report. `tests/Parity/ContractRunnerTest.php` pins the step
script, the Nextcloud session shape, normalization, canonical determinism,
diff semantics and partial-mode behaviour against a scripted transport.

## Known limits

- **Step paths are the core contract's.** This app serves the
  Mastodon-compatible client API (`/api/v1/statuses/{id}`,
  `/api/v1/timelines/{name}`, `/api/v1/instance`) plus its own
  `/api/v1/social/*` routes; it does not mount the standalone contract's
  `/api/v1/posts*` surface. Steps that address unmounted routes record the
  host's real answer — today the client-API 404 from the `/api/{path}`
  catch-all — as contract data, not a tool failure. Comparing this document
  against a standalone reference therefore diverges exactly at those steps;
  use `--ignore` or a per-host reference until a posts-shaped surface exists.
- **Session is the Nextcloud login flow**, not the standalone form shape —
  `SessionFlow` exists so a second producer could share the runner, but this
  tool always selects `SessionFlow::Nextcloud`.
- **No seeded `fxp-*` fixture graph.** The standalone seed is a server-side
  fixture this app does not reproduce; `--post` or a public-timeline `fxp-*`
  post supplies the target, otherwise the seeded-target steps are skipped.
- **`--partial` is the default here** (the standalone aborts on the first
  step it cannot complete). Steps whose ids the host never returned are
  omitted and `provenance.incomplete` says why; `--strict` restores the
  abort-on-first-gap behaviour for apples-to-apples runs.
- **Local content only**: no remote peers are exercised; federation
  outcomes stay covered by the interop suites (`composer run test:interop`,
  `npm run test:e2e`).
