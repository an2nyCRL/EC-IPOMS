# Start here — EC-IPOMS v0.7.11

Read [README.md](README.md). Its **Teacher: start here** section contains all six published demo usernames/passwords, the one-time setup command and a testing checklist.

| Situation | Guide |
| --- | --- |
| Updating your existing café installation | [Update to v0.7.11](UPDATING_v0.7.11.md) |
| Learning how to operate the system | [User guide](docs/USER_GUIDE_v0.7.11.md) |
| Preparing all six teacher logins | [Teacher accounts and passwords](docs/TEACHER_ACCOUNTS_v0.7.11.md) |
| Following the evaluation exercises | [Teacher walkthrough](docs/TEACHER_WALKTHROUGH_v0.7.11.md) |
| Creating another owner or removing owner access | [Owner accounts](docs/OWNER_ACCOUNTS_v0.7.11.md) |
| Demonstrating the first owner from the homepage | [Separate owner demo](docs/OWNER_DEMO_v0.7.11.md) |
| Uploading the complete project and updated SDD with Terminal commands | [GitHub upload](docs/GITHUB_UPDATE_WITH_SDD_v0.7.11.md) |
| Installing on an empty host | [Fresh Docker setup](SETUP_DOCKER_TAILSCALE.md) |
| Reading the full current course SDD | [Updated SDD for v0.7.11](docs/academic/EC-IPOMS_SDD_v0.7.11_Revised.docx) |
| Reviewing executed checks | [Verification](docs/VERIFICATION_v0.7.11.md) |

The full v0.7.11 SDD follows the same course template and clickable Table of Contents, with current password rules, demo inventory and account flows. The previous SDD and original release change note remain linked in the README as historical references.

The stock search now keeps the active input while filtering. Classroom samples are prepared automatically for supported demo installations: during an update with a usable owner, or after the first owner signs in to a new demo. Already loaded samples and classroom edits are retained. Inventory is shared across inventory-authorized roles; no specific username is required to own or view the samples.

After updating and starting the existing classroom system, run `sh setup-teacher-accounts.sh` from its host folder to create the six dedicated teacher accounts. They are not automatically created by the update. The existing owner/password and records stay intact. The command needs a usable existing owner; it cannot claim an ownerless installation. Use `sh setup-teacher-accounts.sh --disable` after the evaluation to revoke those six accounts while preserving history and another usable owner.

Registration and recovery still use five-minute email links. New passwords contain 6–15 characters. Ready-made teacher accounts use synthetic addresses and skip email only as deliberately prepared classroom fixtures. Use a separately registered real-mailbox account to evaluate actual registration or password recovery, and a new isolated owner demo to show first-owner creation.
