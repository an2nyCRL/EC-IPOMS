# Upload EC-IPOMS v0.7.11 using Terminal Git commands

Run these commands yourself in your Mac's Terminal, using your GitHub account. The workflow is **clone → copy clean source → review → commit → push**. This guide does not mean an upload has already happened. Stop at any command that fails and resolve its message before continuing.

Repository: **https://github.com/an2nyCRL/EC-IPOMS**

Use the clean release extracted at **`~/Downloads/EC-IPOMS-v0.7.11`**. Keep the running café installation at its existing location. The GitHub copy will be **`~/Documents/GitHub/EC-IPOMS`**.

The release contains the application, database migrations, dependency lock file, tests, automatic classroom sample definitions, the explicit six-account teacher fixture and published login guide, the teacher-facing README, user/account guides, setup/update instructions, the preserved course SDD at `docs/academic/EC-IPOMS_SDD_v0.7.6_Revised.docx`, and `docs/SDD_CHANGE_NOTE_v0.7.11.md`. Copy the release's contents into the repository root so `app`, `public`, `database`, `deploy`, `docs` and `README.md` are directly visible. Do not put only the ZIP, or another enclosing project folder, into the repository.

## 1. Check Git and clone the existing repository

Open Terminal and check that Git is available:

```sh
git --version
```

If macOS offers to install its command-line tools, finish that installation and run the check again. Then clone the existing repository:

```sh
mkdir -p "$HOME/Documents/GitHub"
git clone https://github.com/an2nyCRL/EC-IPOMS.git "$HOME/Documents/GitHub/EC-IPOMS"
```

An empty-repository warning is normal if no files have been uploaded yet. Cloning also works if the repository already has a README: it preserves that history and checks out the repository's default branch. Do not run `git init` or add `origin` again inside this clone.

If the destination already exists, Git stops without replacing it. Use the **Already cloned** section below before proceeding.

## 2. Copy the clean release into the clone

Paste this whole block. It checks the source and destination before copying and preserves the clone's Git metadata.

```sh
(
  set -eu
  ECIPOMS_RELEASE="$HOME/Downloads/EC-IPOMS-v0.7.11"
  ECIPOMS_REPO="$HOME/Documents/GitHub/EC-IPOMS"

  test -f "$ECIPOMS_RELEASE/README.md"
  test -f "$ECIPOMS_RELEASE/.gitignore"
  test -f "$ECIPOMS_RELEASE/docs/academic/EC-IPOMS_SDD_v0.7.6_Revised.docx"
  test "$(cat "$ECIPOMS_RELEASE/VERSION")" = '0.7.11'
  test -d "$ECIPOMS_REPO/.git"
  case "$(git -C "$ECIPOMS_REPO" remote get-url origin)" in
    https://github.com/an2nyCRL/EC-IPOMS.git|https://github.com/an2nyCRL/EC-IPOMS|git@github.com:an2nyCRL/EC-IPOMS.git) ;;
    *) printf '%s\n' 'This clone points to a different repository.' >&2; exit 1 ;;
  esac
  test -z "$(git -C "$ECIPOMS_REPO" status --porcelain)"

  for ECIPOMS_PRIVATE_PATH in .env storage vendor .git; do
    test ! -e "$ECIPOMS_RELEASE/$ECIPOMS_PRIVATE_PATH"
    test ! -L "$ECIPOMS_RELEASE/$ECIPOMS_PRIVATE_PATH"
  done

  ditto "$ECIPOMS_RELEASE" "$ECIPOMS_REPO"
  test "$(cat "$ECIPOMS_REPO/VERSION")" = '0.7.11'
  printf '%s\n' 'Source copied. Review and commit the files next.'
)
```

Continue only after `Source copied` appears. A failure usually means a path differs, the clone belongs to another repository, it has uncommitted changes, or the extracted folder was already used to run the app. Review existing changes before copying. Use a fresh extraction for this step; keep any working installation and its data intact.

## 3. Review and commit

```sh
cd "$HOME/Documents/GitHub/EC-IPOMS"
git branch --show-current
git status --short
git add .
git diff --cached --stat
git diff --cached --name-only
```

Review the staged filenames. The included `.gitignore` excludes untracked private configuration, runtime storage, database backups, installed dependencies and key files. It does not remove a private file that was already committed, so review an existing repository's changes as well. **`.env.example` is an intended template and may be committed.** The six intentionally published teacher passwords in the README, `docs/TEACHER_ACCOUNTS_v0.7.11.md` and `database/teacher_accounts.json` are part of this classroom fixture and may also be committed. This does not include the existing owner's private password. Your real `.env`, `storage/private`, SQL backups, SMTP passwords and private keys must stay out of the commit. Do not use `git add -f` to include ignored files.

Then commit:

```sh
git commit -m "Update EC-IPOMS to v0.7.11 with six teacher demo accounts"
```

If Git requests your commit identity, replace the example values below with your own name and GitHub-associated email. These settings apply to this clone. You can use the private commit email shown in your GitHub email settings.

```sh
git config user.name "YOUR NAME"
git config user.email "YOUR GITHUB COMMIT EMAIL"
```

Then repeat the commit command. If Git says there is nothing to commit, inspect `git status` and the latest commit before continuing; do not create duplicate files to force a change.

## 4. Push and confirm

```sh
git push --set-upstream origin HEAD
git status
git log -1 --oneline
```

`HEAD` sends the branch you cloned, so these steps do not rename or overwrite another branch. This uses a normal push, without force. If Git rejects the push because the remote changed or the branch is protected, keep the local commit and resolve the reported condition before retrying. Do not use `--force` or reset away existing work.

Open **https://github.com/an2nyCRL/EC-IPOMS** in your browser. Select the branch printed in step 3 if necessary. Confirm that the source folders, `VERSION` showing `0.7.11`, README, the preserved course SDD and the v0.7.11 change note are visible. Record the commit shown by `git log -1` for submission. If the repository is private, grant your teacher the access needed to open it.

## If GitHub asks you to sign in

Use the sign-in already configured on your Mac. For HTTPS Git operations, a GitHub account password is not accepted. A supported credential helper or GitHub CLI can authenticate Git; if you use a personal access token, enter it only at the credential prompt. Give it access to this repository and the permissions needed to push its contents.

If GitHub CLI is already installed, run:

```sh
gh auth login
```

Choose **GitHub.com → HTTPS → Login with a web browser**, and accept authentication for Git when offered. If necessary, run `gh auth setup-git` to configure Git to use that authenticated CLI account. Then retry the clone or push that needed authentication. Do not place a token in the repository URL, source files or chat.

If GitHub CLI is not installed, use an existing Git credential helper or your repository-scoped token at Git's prompt. GitHub's authentication documentation below explains the supported choices.

## Already cloned: preserve the current work

If `~/Documents/GitHub/EC-IPOMS` already exists, inspect it first:

```sh
cd "$HOME/Documents/GitHub/EC-IPOMS"
git remote get-url origin
git status --short
```

The remote must identify `an2nyCRL/EC-IPOMS`. Preserve any uncommitted work. For a clean clone with an existing commit and an upstream branch, run `git pull --ff-only` before copying the new release. Stop if it reports a conflict, divergent history or missing upstream; do not reset or force-push. A still-empty clone has no commit to pull: after confirming its remote and clean state, continue at step 2. If uncertain, make a new clone in a different empty folder and use that path consistently in the copy and commit steps.

## Check the teacher-facing material after upload

Open `README.md` in the repository. Its **Teacher: start here** section should show the classroom URL, all six teacher usernames/passwords, the required setup command, a role table, an operating sequence and an evaluation checklist. Confirm these linked files open:

- `docs/TEACHER_ACCOUNTS_v0.7.11.md`
- `docs/USER_GUIDE_v0.7.11.md`
- `docs/TEACHER_WALKTHROUGH_v0.7.11.md`
- `docs/OWNER_ACCOUNTS_v0.7.11.md`
- `docs/OWNER_DEMO_v0.7.11.md`

The archive deliberately includes the six public classroom fixture passwords. It excludes the existing owner's private password, private credentials and the running database. The host must apply v0.7.11 and run `sh setup-teacher-accounts.sh` before those logins exist on the selected installation. Uploading the repository does not create live accounts.

The teacher can use the ready-made role logins after setup. Genuine registration, owner-invitation and password-reset tests use separately registered real-mailbox accounts; the preset teacher accounts have synthetic addresses. If the repository is private, provide the teacher repository access separately from application access.

## Repository URL and deployed URL

The GitHub link lets your teacher inspect and download the project. The running POS remains at the address printed by your existing deployment's startup/status command. Keep its host, Docker and network running for testing. GitHub Pages provides static hosting and does not run this PHP/MySQL/Docker system.

## Official references

- [Cloning a repository, including an empty repository](https://docs.github.com/en/repositories/creating-and-managing-repositories/cloning-a-repository)
- [Committing and pushing a branch](https://docs.github.com/en/repositories/creating-and-managing-repositories/quickstart-for-repositories)
- [Authentication to GitHub](https://docs.github.com/en/authentication/keeping-your-account-and-data-secure/about-authentication-to-github)
- [GitHub CLI authentication and Git credential setup](https://docs.github.com/en/github-cli/github-cli/authenticating-with-github-cli)
- [What GitHub Pages hosts](https://docs.github.com/en/pages/getting-started-with-github-pages/what-is-github-pages)
