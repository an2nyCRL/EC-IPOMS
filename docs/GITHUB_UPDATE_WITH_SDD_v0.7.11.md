# Upload EC-IPOMS v0.7.11 and the revised SDD

This source folder contains the complete v0.7.11 application, all six published teacher-account logins and the fully revised v0.7.11 SDD. It is prepared for a manual Git push to [an2nyCRL/EC-IPOMS](https://github.com/an2nyCRL/EC-IPOMS). These instructions do not mean the repository has already been updated.

This publication copy includes the revised SDD and the [owner-demo filename fix](OWNER_DEMO_FILENAME_FIX_v0.7.11.md), which renames the helper to `profile-cli.php` and supports existing owner-demo images. Use that fix guide when applying only the patch to an existing host or Git clone. [GITHUB_PUBLICATION.json](../GITHUB_PUBLICATION.json) records the current source revision. Original `RELEASE.json` and versioned QA evidence retain their original release scope. The previous SDD remains in `docs/academic/` because historical packaging and update checks refer to it; the README links to the new SDD for current review.

## 1. Extract the upload package

Download `EC-IPOMS-v0.7.11-GitHub.zip` to Downloads and double-click it in Finder. The resulting source folder should be:

`~/Downloads/EC-IPOMS-v0.7.11-GitHub`

Use that fresh source folder for these steps. Your running POS stays at `~/Documents/EC-IPOMS-v0.6.3`; its private settings, database and Docker volumes are not needed for a source-code upload.

Open Terminal and check:

```sh
git --version
ls "$HOME/Downloads/EC-IPOMS-v0.7.11-GitHub/VERSION"
```

If macOS offers to install command-line tools, complete that installation first. If the `ls` command cannot find the file, check the extracted folder name before continuing. Stop at any command that fails; do not continue with later steps after an error.

## 2. Prepare the repository and copy the source

Paste the entire block below. It checks the source, clones the repository if needed, updates a clean existing clone, and then copies the project contents into its root. It stops if the destination is another repository or has uncommitted changes.

```sh
(
  set -eu
  ECIPOMS_SOURCE="$HOME/Downloads/EC-IPOMS-v0.7.11-GitHub"
  ECIPOMS_REPO="$HOME/Documents/GitHub/EC-IPOMS"

  test "$(cat "$ECIPOMS_SOURCE/VERSION")" = '0.7.11'
  test -f "$ECIPOMS_SOURCE/GITHUB_PUBLICATION.json"
  test -f "$ECIPOMS_SOURCE/.gitignore"
  test -f "$ECIPOMS_SOURCE/setup-teacher-accounts.sh"
  test -f "$ECIPOMS_SOURCE/docs/academic/EC-IPOMS_SDD_v0.7.11_Revised.docx"

  for ECIPOMS_PRIVATE in .env storage vendor .git backups deployment/private config/local.php; do
    test ! -e "$ECIPOMS_SOURCE/$ECIPOMS_PRIVATE"
    test ! -L "$ECIPOMS_SOURCE/$ECIPOMS_PRIVATE"
  done

  mkdir -p "$HOME/Documents/GitHub"
  if [ ! -e "$ECIPOMS_REPO" ]; then
    git clone https://github.com/an2nyCRL/EC-IPOMS.git "$ECIPOMS_REPO"
  fi
  test -d "$ECIPOMS_REPO/.git"
  case "$(git -C "$ECIPOMS_REPO" remote get-url origin)" in
    https://github.com/an2nyCRL/EC-IPOMS.git|https://github.com/an2nyCRL/EC-IPOMS|git@github.com:an2nyCRL/EC-IPOMS.git) ;;
    *) printf '%s\n' 'Stopped: this folder points to another repository.' >&2; exit 1 ;;
  esac
  if [ -n "$(git -C "$ECIPOMS_REPO" status --porcelain)" ]; then
    printf '%s\n' 'Stopped: the repository has uncommitted changes. Review them before copying.' >&2
    exit 1
  fi
  if git -C "$ECIPOMS_REPO" rev-parse --verify HEAD >/dev/null 2>&1; then
    git -C "$ECIPOMS_REPO" pull --ff-only
  fi

  ditto "$ECIPOMS_SOURCE" "$ECIPOMS_REPO"
  test "$(cat "$ECIPOMS_REPO/VERSION")" = '0.7.11'
  printf '%s\n' 'Source copied successfully. Review and commit the files next.'
)
```

Continue after `Source copied successfully` appears. An empty-repository warning from a first clone is normal; it has no existing commit to pull. A failed pull, different remote, non-Git destination, or uncommitted work must be resolved before copying. Do not delete the existing folder, reset changes, or force a push to bypass those conditions.

The resulting repository root contains `README.md`, `VERSION`, `app/`, `public/`, `database/`, `deploy/` and `docs/`. The ZIP itself and another enclosing project folder do not belong inside the repository.

## 3. Review and stage

```sh
(
  set -eu
  cd "$HOME/Documents/GitHub/EC-IPOMS"
  git branch --show-current
  git status --short
  git add .
  git diff --cached --stat
  git diff --cached --name-only
)
```

The new SDD should appear as `docs/academic/EC-IPOMS_SDD_v0.7.11_Revised.docx`. README and START_HERE now link to it, and the application source is v0.7.11. A first upload lists the whole project; a repository already on v0.7.11 mainly shows the documentation additions.

Review the filenames before committing. The supplied `.gitignore` excludes untracked private settings, runtime storage, backups, installed dependencies and key files. It does not remove a private file that was already tracked. Keep real `.env` files, SMTP passwords, private keys, database backups and the running installation's private files out of the commit. `.env.example` and the six deliberately public classroom fixture passwords are intended project content. Do not use `git add -f` for ignored private files.

## 4. Commit and push

```sh
(
  set -eu
  cd "$HOME/Documents/GitHub/EC-IPOMS"
  git commit -m "Update EC-IPOMS v0.7.11 and revised SDD"
  git push --set-upstream origin HEAD
  git status
  git log -1 --oneline
)
```

`HEAD` pushes the branch displayed in step 3. A new clone checks out the repository's default branch; an existing clone keeps its selected branch. If this is a feature branch, open that branch on GitHub and use the repository's normal pull-request process to include it in the default branch. The commands do not rename a branch or force an overwrite.

If Git asks for a commit identity, configure your own name and GitHub-associated commit email in this clone, then repeat the commit command:

```sh
git -C "$HOME/Documents/GitHub/EC-IPOMS" config user.name "YOUR NAME"
git -C "$HOME/Documents/GitHub/EC-IPOMS" config user.email "YOUR GITHUB COMMIT EMAIL"
```

If there is nothing to commit, check `git status` and `git log -1 --oneline`; the same files may already be committed. A non-fast-forward or protected-branch rejection leaves the local commit intact. Resolve that reported condition before retrying; do not force-push.

If the commit succeeded but authentication or the push failed, resolve that error and retry only the push:

```sh
git -C "$HOME/Documents/GitHub/EC-IPOMS" push --set-upstream origin HEAD
```

## 5. Confirm the teacher's submission

Open [the repository](https://github.com/an2nyCRL/EC-IPOMS) and select the pushed branch if necessary. Confirm:

1. `VERSION` shows `0.7.11`, and application source folders are visible at the root.
2. README shows the classroom URL and all six teacher usernames/passwords.
3. README's SDD link opens `EC-IPOMS_SDD_v0.7.11_Revised.docx` under `docs/academic/`.
4. The teacher guide, user guide and owner-demo instructions open.
5. The teacher can access the repository if it is private.

The GitHub push publishes source and documents. The POS continues to run from the hosting Mac. For live testing, keep its Docker services and network available, and finish the v0.7.11 host update and `sh setup-teacher-accounts.sh` as explained in [the teacher-account guide](TEACHER_ACCOUNTS_v0.7.11.md). Uploading files does not create accounts on the live host.

## If GitHub requests authentication

Use the Git authentication already configured on your Mac. GitHub account passwords are not accepted for HTTPS Git operations; use a supported credential helper, personal access token or configured SSH authentication. Enter a token only at the credential prompt, never in a URL, source file or chat.

If GitHub CLI is already installed, `gh auth login` can sign in through a browser; `gh auth setup-git` configures Git to use that authentication. GitHub Desktop is not required. See the official authentication instructions below if cloning or pushing fails.

## Official references

- [Cloning a repository](https://docs.github.com/en/repositories/creating-and-managing-repositories/cloning-a-repository)
- [Git push](https://git-scm.com/docs/git-push)
- [Authentication to GitHub](https://docs.github.com/en/authentication/keeping-your-account-and-data-secure/about-authentication-to-github)
