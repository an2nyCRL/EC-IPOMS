# EC-IPOMS v0.7.11: owner-demo filename fix

Prepared December 5, 2026 (Asia/Manila).

## What this fixes

The original source contained two different files named `Profile.php` and `profile.php` in `deploy/owner-demo/`. They cannot coexist reliably on a case-insensitive filesystem. The reviewed GitHub revision (`d3e6e115cdd2e31c1a37b863f1e04edd91abb908`) contained the class but was missing the lowercase command-line helper.

The corrected source has these two files:

| File | Purpose |
| --- | --- |
| `deploy/owner-demo/Profile.php` | Owner-demo profile class; original contents preserved. |
| `deploy/owner-demo/profile-cli.php` | Command-line helper for creating, verifying and initializing an isolated owner demo; original helper contents preserved under the new name. |

Setup commands, the Docker build and its file allowlist, and maintained launcher tests use the new helper name. Profile verification also supports the old helper name inside an already-built owner-demo image. New images contain only the two distinct names above.

The application version remains `0.7.11`. This is a deployment-source correction; account creation rules, passwords, permissions, UI, inventory and database schema are unchanged. No new teacher accounts are created by applying it. The current SDD's documented behavior does not need a rewrite for this internal filename change.

## 1. Extract the repair package

Download `EC-IPOMS-v0.7.11-owner-demo-fix.zip` and double-click it in Finder. The extracted folder should be:

`~/Downloads/EC-IPOMS-v0.7.11-owner-demo-fix`

This is a small patch, not a full replacement installation. Its Python installer includes the missing helper, so it works with the current Git clone as well as a complete v0.7.11 source folder. It also handles the known case-collision states safely instead of asking you to delete `profile.php` by hand.

Open Terminal and check:

```sh
python3 --version
ls "$HOME/Downloads/EC-IPOMS-v0.7.11-owner-demo-fix/apply-owner-demo-fix.py"
```

Python 3 is required; there are no additional Python packages to install. If either command fails, stop and check the extracted folder or Python installation. Do not continue after an error in any later step.

## 2. Apply it to the running system's source folder

Paste this entire block:

```sh
(
  set -eu
  cd "$HOME/Downloads/EC-IPOMS-v0.7.11-owner-demo-fix"
  python3 apply-owner-demo-fix.py --target "$HOME/Documents/EC-IPOMS-v0.6.3" --check
  python3 apply-owner-demo-fix.py --target "$HOME/Documents/EC-IPOMS-v0.6.3"
)
```

The older folder name `EC-IPOMS-v0.6.3` is fine: the installer checks the version **inside** the folder and requires v0.7.11. `--check` validates the plan without writing; the second command actually applies the patch.

Successful application prints `Applied successfully` and the backup folder location. A repeated application prints `Already installed`. The backup is a separate sibling folder beside the project and contains only affected source files. It is not a database backup.

The installer preserves installation settings, private profiles and runtime storage. It refreshes the source manifests using that target's own existing public-file inventory. It does not copy private files into the manifests or call Docker, Git, MySQL or email services.

**No `upgrade-system.sh`, service restart, database migration or existing owner-demo image rebuild is required for this patch.** Existing owner-demo verification accepts the old helper inside its image. A future new owner demo will build its image from the corrected Dockerfile automatically. Do not rerun initial setup for an existing demo.

## 3. Apply it to the GitHub source clone

The running installation and Git clone are separate folders; both need the correction. Paste:

```sh
(
  set -eu
  cd "$HOME/Downloads/EC-IPOMS-v0.7.11-owner-demo-fix"
  python3 apply-owner-demo-fix.py --target "$HOME/Documents/GitHub/EC-IPOMS" --check
  python3 apply-owner-demo-fix.py --target "$HOME/Documents/GitHub/EC-IPOMS"
)
```

This keeps the revised SDD already in the Git clone. The host and Git clone may have different document inventories; the installer preserves that distinction.

Keep using the patched source folders. Copying the old unpatched v0.7.11 ZIP over them later would undo this correction. If you still use `~/Downloads/EC-IPOMS-v0.7.11-GitHub` as a source-copy folder, apply the same installer to that folder before copying from it again.

## 4. Stage the correction in Git

Use the explicit file list below; it stages this patch without broadly adding installation files. The block stops if the clone is not on `main` or already has staged changes to review.

```sh
(
  set -eu
  cd "$HOME/Documents/GitHub/EC-IPOMS"
  if [ "$(git branch --show-current)" != main ]; then
    printf '%s\n' 'Stop: this clone is not on main. Review the branch before continuing.' >&2
    exit 1
  fi
  if ! git diff --cached --quiet; then
    printf '%s\n' 'Stop: there are already staged changes. Review those before staging this fix.' >&2
    exit 1
  fi
  git add -- \
    setup-owner-demo.sh \
    deploy/owner-demo/Profile.php \
    deploy/owner-demo/profile-cli.php \
    deploy/owner-demo/common.sh \
    deploy/owner-demo/Dockerfile \
    deploy/owner-demo/Dockerfile.dockerignore \
    tests/owner-demo-launchers-v073.py \
    tests/teacher-accounts-launcher-v0711.py \
    tests/classroom-launcher-v079.py \
    README.md \
    GITHUB_PUBLICATION.json \
    source-manifest.json \
    MANIFEST.sha256 \
    OWNER_DEMO_FILENAME_FIX.json \
    docs/GITHUB_UPDATE_WITH_SDD_v0.7.11.md \
    docs/OWNER_DEMO_FILENAME_FIX_v0.7.11.md \
    docs/qa/owner-demo-filename-fix
  git diff --cached --check
  git diff --cached --stat
  git diff --cached --name-status
)
```

Review the listed paths. The verified repository never tracked the missing lowercase helper, so this repository does not need a `git rm` or case-only `git mv`. The new helper should appear as an added file. The class is included in the staging command to cover restoration if needed; when unchanged, it will not appear in the diff.

## 5. Commit and push manually

After reviewing the staged files:

```sh
(
  set -eu
  cd "$HOME/Documents/GitHub/EC-IPOMS"
  git commit -m "Fix owner demo filenames for macOS"
  git push origin main
  git status --short
)
```

An empty final status means there are no remaining local changes. If Git reports a rejected push, stop and inspect the message; do not force-push. The patch installer has not uploaded anything itself.

On GitHub, open `deploy/owner-demo/` and confirm both `Profile.php` and `profile-cli.php` exist. Your POS URL and teacher logins stay the same. Uploading source to GitHub does not change which computer hosts the live POS.

## Validation and limits

The final runtime correction passed **68 focused grouped scenarios**: 8 owner-profile checks, 11 owner-demo launcher checks, 22 teacher-account launcher checks, 20 classroom launcher checks and 7 new/legacy-helper dispatcher scenarios. Eleven shell/PHP/Python syntax checks also passed. The checked source paths have no case-insensitive collisions.

The compatibility scenarios ran the actual shell function and PHP dispatcher against new-only and legacy-only layouts, preferred the new helper when both existed, rejected tampered profiles and preserved failures without falling back after a new helper had already refused. Test profiles remained byte-identical.

These checks used native PHP, disposable SQLite and mocked Docker operations. They do not claim a live Docker build, macOS execution, real MySQL, SMTP delivery or deployment verification. Patch-application checks are recorded separately in the repair ZIP.

`docs/qa/owner-demo-filename-fix/verification.json` records the focused checks and their scope. `OWNER_DEMO_FILENAME_FIX.json` identifies the original and corrected runtime fingerprints. Original `RELEASE.json` and versioned QA files remain historical evidence for the original release. The current source and checksum manifests describe the patched files.
