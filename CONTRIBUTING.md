# Contributing

This package is development-only until Hypervel 0.4 is released — see the
notice at the top of the [README](README.md). Changes land on `main` through
pull requests.

## Development setup

The suite needs PHP 8.4 or 8.5 with the Swoole and Redis extensions that
`hypervel/components` requires, plus PCOV for the coverage gate. CI runs in
`ghcr.io/ipsocode/hypervel/ci-alpine:<php>-latest`, which has all of them, and is the
simplest way to match it:

```sh
docker run --rm -it -v "$PWD":/app -w /app -e OTEL_SDK_DISABLED=true \
    ghcr.io/ipsocode/hypervel/ci-alpine:8.4-latest bash
composer update
```

`OTEL_SDK_DISABLED=true` matters in that image: without it the framework's
OpenTelemetry exporters stay on, find no collector, and every run logs failed
exports. `testbench.yaml` sets it for the Testbench commands (`composer test`,
`composer test:coverage`, the database script); the variable above is for a plain
`vendor/bin/phpunit`.

No `composer.lock` is committed. Every install resolves against the current
`hypervel/components` `0.4.x-dev` on Packagist, as CI does, so a framework
change that breaks this package shows up here first. Composer downloads
GitHub-hosted packages through GitHub's API; give it a GitHub token (for
example through `COMPOSER_AUTH`) if you hit the anonymous rate limit.

### Pins in `composer.json`

Three things in `composer.json` hold a version back on purpose. Each says when
it was set, why, and what lets it go; the release issue lists everything that changes when
Hypervel 0.4 is released.

| Pin | Since | Why | It goes when |
|---|---|---|---|
| `"phpunit/phpunit": "~13.4.3"` | 2026-10-20 (`13.3.*` earlier that day, `>=13.0.3 <13.4` from 2026-10-02) | The constraint `hypervel/components` keeps in its own `require-dev`, with ParaTest `^7.27.2`, its floor for PHPUnit 13.4. Components' parallel runner builds PHPUnit's internal `PhpHandler`, whose constructor changed in 13.4.0, so an untested minor release can break `--parallel`, and with it `composer test:coverage`, before any test runs; Testbench conflicts with 13.5. | `hypervel/components` lifts its own constraint, once Testbench is verified on PHPUnit 13.5: move this one to match. Composer never reads a dependency's `require-dev`, and Dependabot is told to leave PHPUnit alone, so this is done by hand. |
| `"config": {"platform": {"ext-swoole": "6.3.0"}}` | 2026-12-09 (`6.3.0RC1` from 2026-10-19) | `hypervel/components` `0.4.x-dev` requires `ext-swoole` `^6.3.0-stable` and runs its own tests on Swoole 6.3.0, its floor; the CI image runs 6.3.1, which satisfies it. The pin makes every install resolve for that floor, whatever the machine running Composer has; a pin below what components requires fails resolution, as `6.3.0RC1` did once components required a stable release. 6.3.0RC1 could deadlock a test worker: its async thread pool's `shutdown()` cleared its running flag without the mutex its threads check it under, so the join at the end of a test's event loop could wait forever (`src/os/async_thread.cc`); 6.3.0 clears it under that mutex. | `hypervel/components` raises its `ext-swoole` floor: move the pin to match. Dependabot never reads `config.platform`, so this one is moved by hand. |
| `"hypervel/components": "0.4.x-dev"`, with `"minimum-stability": "dev"` and `"prefer-stable": true` | the first release | Hypervel 0.4 exists only as the `0.4.x-dev` branch. | Hypervel 0.4 is released: require `^0.4` and drop both stability keys (the release issue). |

## Checks

| Command | What it runs |
|---|---|
| `composer conventions` | The conventions check (below), in plain PHP: no install needed |
| `composer lint` | php-cs-fixer in dry-run mode; `composer lint:fix` applies the fixes |
| `composer analyse` | PHPStan over `src/`, at the level `phpstan.neon` sets |
| `composer test` | The suite through the Testbench CLI |
| `composer test:parallel` | The suite through ParaTest |
| `composer test:coverage` | The suite under PCOV, failing below 100% line coverage |

A test runs inside a coroutine, and one whose coroutines never return is
aborted after 60 seconds and reported as risky, which fails the run
(`phpunit.xml` says why); the worker goes on to the next test.

php-cs-fixer and PHPStan are configured like `hypervel/components`:
`.php-cs-fixer.dist.php` loads its rules, verbatim, from
`.github/php-cs-fixer-rules.php`, and `phpstan.neon` carries its level, analysis
settings and framework extensions. Keep them in step with `hypervel/components`,
so a finding here is a finding there. An inline PHPStan ignore names its error
and says why: `@phpstan-ignore <identifier> (<reason>)`.

The conventions check, `.github/scripts/conventions.php`, fails CI on what
would otherwise be checked by eye: `Illuminate\` or `Laravel\` anywhere
(docblocks and strings too), container array-access, `@codeCoverageIgnore`, a
bare `@phpstan-ignore-line`, a coverage gate below 100%, and raw SQL, `eval()`,
`unserialize()`, shell commands, `sleep()` or `exit` in shipped code. It also
holds the names this package writes where the application writes too: context
keys `__acl.*`, cache and lock keys `acl:*`, commands
`acl:<verb>`, publish tags `acl-*`, env vars `AUDITING_*` and
`config/acl.php`. Each violation is reported on its line. This package's
settings are `.github/conventions.php`; a genuine exception is an entry in its
`allowed` list, `'<path>' => [<exact number of hits>, '<why>']`, and the check
fails once the count stops matching either way.

Reviews follow the maintainers' `pr-review` skill, with `review-acl`, which
says where in this package to look first; both are skills on their Claude
accounts. Ask Claude Code to review your branch with them before you push, or a
pull request by its number. The scan they run needs no skill:
`bin/review-scan.sh` flags what a diff adds or removes, `git diff
origin/main...HEAD | bash bin/review-scan.sh`. No review runs in CI.

CI (`.github/workflows/tests.yml`) runs for every pull request into `main`, each
job once the one it needs has passed: the conventions check, on the bare runner
in seconds (`.github/workflows/initial.yml`); code style, PHPStan and the suite
under the 100% coverage gate on PHP 8.4; then PHPStan and the suite on PHP 8.5.
A push to a branch without a pull request runs nothing, so open a draft pull
request to get CI early. A pull request into any other branch, such as an
umbrella issue's feature branch, runs nothing: CI runs on that branch's own pull
request into `main`, so run the checks locally before opening one. `main` is
protected: it changes only through a pull request that is up to date with it,
passes the conventions check and PHP 8.4 (PHP 8.5 reports, but does not hold a
merge), and has every review conversation resolved. A review comments rather
than blocks, and each comment is a conversation to resolve. A pull request that
changes a setup file — anything listed in `.github/CODEOWNERS` — also needs an
approving review from the maintainer. A change that leaves a line of `src/`
uncovered fails its own pull request, at `PHP 8.4`, and a release runs the gate
again.

Most of `.github/` is shared by the ipsocode/hypervel-* packages and imported
from one copy: the workflows, the scripts, the php-cs-fixer rules, the issue and
pull request templates, `CODEOWNERS`, `dependabot.yml`, the release-notes config
and the security policy. So are this package's guide, the root `AGENTS.md`,
which `CLAUDE.md` imports, and the review's scan, `bin/review-scan.sh`. Each of
them but the pull request template says so in its first lines. A pull request
may still change one; the maintainer carries the change into the shared copy,
and the next import brings it to every package. One part of `.github/` is this
package's own: `conventions.php`, the check's settings. `.gitignore` leaves
Claude Code's local state in `.claude/` out.

## Coroutine safety

A Hypervel worker is long-lived and serves many requests at once as coroutines,
so state that would be per-request in PHP-FPM is shared here. Every change is
held to these rules; [Coroutines](src/docs/coroutines.md) explains why.

- No new `static` property unless it has a `flushState()` and is reset from
  `src/Testing/TestState.php`.
- Request-scoped state lives in `Hypervel\Context\CoroutineContext` (as
  `withoutACL()` scopes and audit batches do), never in a static or a
  container rebinding.
- Worker-global switches (`disableACL()`,
  `Audit::$aclGloballyDisabled`) stay untouched, or are documented as
  boot-only.
- No native `sleep()`/`usleep()`, blocking I/O or `exit()` on a request path.
- Hypervel APIs only, never `Illuminate\*`.
- New behavior comes with a test. `@codeCoverageIgnore` is not a way past the
  coverage gate.

## Pull requests

Fill in the pull request template and label the pull request with the type it
ticks. There is no changelog file: each release's notes are generated from the
titles of the pull requests it contains, grouped by those labels
(`.github/release.yml`), so write the title for someone reading the release. A
pull request labeled `breaking-change` makes the next release at least a minor
version.

## Releasing

For maintainers. A release is an annotated `vX.Y.Z` tag on `main` plus a GitHub
Release carrying the notes. Packagist reads versions off the tags, through its
hook on the repository, so nothing is uploaded.

Run the **publish** workflow on `main` (Actions → publish → *Run workflow*).
Leave the bump on `auto` — minor if a pull request merged since the previous
tag is labeled `breaking-change`, patch otherwise — or pick `patch`, `minor`
or `major`, or type an exact version. *Highlights* go at the top of the notes;
*dry run* shows the plan without tagging.

The workflow runs the full suite on PHP 8.4 and 8.5, with the coverage gate on
8.4, and only then tags the commit and publishes the Release. The notes are
generated from the pull requests merged since the previous tag. A `v*` tag
pushed by hand goes through the same suite and gets the same Release.

Composer installs a release as GitHub's archive of its tag, which leaves out
every path `.gitattributes` marks `export-ignore`: `.github/`, `AGENTS.md`,
`bin/`, the agent docs in `docs/ai/`, the tests, the workbench and the
development configs. A new top-level file or directory ships unless it is added
there; `git archive HEAD | tar -t` lists what would.
