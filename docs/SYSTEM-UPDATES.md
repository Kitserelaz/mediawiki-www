# MediaWiki system updates

Use **System updates** in the CloudWiki admin panel. A check reads the live revision. Release tests create a separate review branch. Deployment promotes a specific successful result, and only the native deployment controller can change production.

Scheduled core and extension updates retry temporary failures immediately, then 1, 5 and 15 minutes after each failure. The worker retains the original window and selected revisions. A changed checkout requires another scan and full validation. A current tested candidate can resume at inspection. A policy change or an hour overdue cancels a pending retry. A rejected revision, explicit cancellation or failed integrity check does not authorize another deployment.

The worker checks incomplete workflow dispatches by operation ID. It retries status reads on the same run. The backup service looks up its operation tag before retrying an upload and repeats restore checks on the same snapshot. During publication recovery the worker checks GitHub main, the live checkout and native progress. A confirmed deployment is recorded once. A confirmed rollback with the tested commit still on main can retry activation without another push. An unresolved publication requires operator review after retries run out.

The PHP runtime cache excludes all farm sources. Subdivision verifies the frozen sources, dependencies, checkout, PHP syntax and selected registrations. Integration or skin failures add the affected checks to subdivision after the unchanged farm passes. Only a complete passing suite can publish an automatic candidate. If final validation finds another failure, subdivision resumes on the smaller selection.

Scheduled cycles starting in the same UTC hour share one verified updater backup for production and beta. The worker and controller require the same restore record, no older than 30 minutes. A missing, replaced or expired record stops reuse. Manual releases still require a new backup. The independent backup timer is unchanged.

Scheduled extension updates freeze eligible commits from one scan. The worker first tests the entire selection. It halves rejected groups recursively, then validates the survivors together. Only a revision that fails on its own enters quarantine. When passing groups conflict, earlier entries take priority and conflicting additions are held for this cycle. Maintenance review holds also stay separate from quarantine. Diagnostic runs cannot publish a branch. Only the final passing selection can trigger one verified backup and deployment. Temporary infrastructure failures use the retry schedule.

## What the workflow accepts

The worker dispatches [system-update.yml](../.github/workflows/system-update.yml) on main with a UUID and an exact JSON plan. The base must equal the clean workflow checkout. Neither credentials nor a repository URL are plan fields.

- Core accepts a higher stable patch on the installed release line. Both distribution archives must pass GPG verification using the [Wikimedia key list](https://www.mediawiki.org/keys/keys.html) and the pinned primary signing fingerprint in [system_update.py](../scripts/system_update.py). The old archive must match its recorded hash. When the release signer changes, verify the replacement independently and review the fingerprint change in Git.
- Extensions must be top-level vendored components with a commit and an approved branch or version tag in [upgrade-targets.json](upgrade-targets.json). Only the currently pinned release branch, a previously selected publisher main/master branch or a newer same-major tag is allowed. The selected SHA must descend from the recorded commit and remain on the approved branch. Tags must still point to the exact SHA. Investigate moved refs, older histories, coordinated updates and Composer-managed packages separately.
- The updater applies the difference between the two upstream versions to the farm copy. It keeps local files and rejects conflicting edits, symlinks and Git links. Core never replaces farm settings, uploads, cache directories, bundled extension copies or skins. Refresh extensions separately when a core patch includes bundled fixes.
- Changed requirements use the pinned Composer in a disposable container with a copy of the dependency inputs, no App token and no Composer scripts. Existing dev installation mode is preserved. The regular checkout verifier remains authoritative for compatibility patches and supplemental vendored hashes. Follow [VENDORED-SOURCES.md](VENDORED-SOURCES.md) for changes that require regenerating those records or coordinating multiple dependency trees.
- Changes to database update hooks, migrations, schema files or major dependency versions require review. A successful test for such a change produces a review branch only. Use the [maintenance procedure](ZERO-DOWNTIME.md) when a database update is required. These checks are conservative and cannot prove arbitrary upstream PHP is safe.

## Test, publish and recover

Preparation produces a one-parent Git bundle. A second, read-only job checks its commit and parent, verifies the checkout, runs the farm tests, builds the immutable PHP runtime, lints PHP and runs the disposable ManageWiki, search, registration and skin checks. A separate write job imports the exact tested commit without executing it and creates `cloudwiki/update-<operation>`. The workflow never writes main. Review branches remain available for inspection until removed by a maintainer.

The worker rechecks the successful workflow, test job, plan digest, parent, live checkout and branch head. It requires the MariaDB backup service to upload and restore-verify both farm archives on AWS. Under the deployment lock, the native controller verifies the fresh backup marker and exact candidate, checks capacity, runs read-only preflight, then advances main with an exact lease and a single-parent fast-forward. The online release restarts the native services, runs the usual probes and boots every active wiki to read site statistics. No migration is allowed in this path.

The controller starts PHP checks in transient systemd services as `www-data` with the native web service's environment file and write paths. The deployment worker keeps its existing sandbox and needs no permission to switch user IDs. When changing the controller, exercise preflight and the health probes from the worker's sandbox before retrying a failed operation.

If activation fails, check the deployment output and compare main and the live checkout. The controller attempts to resume the previous code after an online failure. It never rewrites GitHub history or restores databases. A failed activation can leave main ahead. Inspect the cause and submit a forward correction or a reviewed revert before attempting another release. After a successful update, **Test rollback** prepares a new code-only inverse of the most recent updater commit if it is still live. The normal testing and deployment gates apply again.

## Rehearsal

From this repository, a maintainer can exercise the exact bundle transport and isolated test jobs without publishing a branch or changing the farm.

```sh
gh workflow run system-update.yml --ref main \
  -f operation="$(uuidgen | tr '[:upper:]' '[:lower:]')" \
  -f plan="{\"kind\":\"verify\",\"base\":\"$(git rev-parse HEAD)\"}"
```

Use a local checkout at the same commit as main. The staging job must be skipped for this rehearsal. Run `python3 -m unittest discover -s scripts/tests` and `python3 scripts/verify-checkout.py` before changing the workflow or controller. Install the reviewed controller at `/usr/local/libexec/cloudwiki-native.py` and review the native configuration baseline after updating the panel services.

## Local production edits

Checks and review-branch tests can run with unpublished production changes. Tests cover the pinned Git revision. They exclude unpublished edits. The extension scan holds individual extensions when upstream changes overlap known local edits.

For system updates, the native controller compares the tested commit with the live checkout before the AWS backup, before publishing and before fast-forwarding main. It checks both ends of renames, the index, untracked files and ignored paths at risk of replacement. An overlap stops the release. Resolve the conflicting edits and run a fresh check. No extra Git worktree is needed.

The five most recent local edit backups are private under the deployment state directory in `update-edits/`. Each includes a status manifest, the staged patch and a tar archive of local files. Online recovery reverses the tested change while preserving unrelated edits.

Core and extension updates can proceed with added, changed or missing native configuration files. The panel reports these differences and leaves the accepted baseline unchanged. Regular deployments still require a clean checkout and matching configuration.
