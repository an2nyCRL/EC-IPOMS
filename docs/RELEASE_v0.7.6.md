# EC-IPOMS v0.7.6 — email-only accounts

SMS has been removed at the user's request. Registration, owner invitations and password recovery use email links. Existing café accounts, the visual design, orders, tables, kitchen work, inventory, reports and supplied payment QR are retained.

## Account behavior

New employees register themselves, verify their mailbox, choose a password and await an owner's role approval. There is no phone-verification screen or SMS recovery route. Optional contact and emergency-contact fields remain available as ordinary profile information.

On an unclaimed installation, first-owner registration is available only for the mailbox selected locally during setup. Once complete, the owner route is sealed. An existing owner can invite additional owners through **Staff access → Owners**; each recipient accepts and chooses their own credentials. Public employee signup cannot grant owner permissions.

Owner demotion and deactivation preserve historical attribution. Another usable active owner must remain. The teacher can have an individual owner account on an evaluation installation; complete invitation acceptance before submitting the normal application URL. The invitation itself expires after five minutes and is not the deployed URL.

## Safe upgrade from v0.7.5

Active Compose profiles no longer mount SMS settings or start an SMS worker. The application does not read the old provider configuration. Compatibility classes overwrite the old sender code, and old SMS CLI commands return a disabled response before opening configuration or the database.

The updater locates any earlier SMS container by the existing project's exact Docker labels, verifies its identity, disables restart and stops it before backup/migration. It verifies independently that no retired worker remains running, including workers absent from the new Compose model. Setup/status actions do not create new SMS settings.

Migration 014 and its historical records remain intact to support databases already upgraded to v0.7.5. No migration is edited or rolled back, and no private file, phone history or queue row is deleted by this release. The retained migration does not enable SMS or require new SMS database grants.

Use [UPDATING_v0.7.6.md](../UPDATING_v0.7.6.md) with the existing installation and project. Keep the original private configuration, database and tunnel identity. There is no need to configure Semaphore or run an SMS setup command.

## Submission preparation

[Teacher testing](TEACHER_TESTING_v0.7.6.md) covers the role and business workflows to exercise on an evaluation copy. [Submission status](SUBMISSION_STATUS_v0.7.6.md) records the remaining GitHub, URL and academic-document requirements. The [updated v0.7.6 SDD](academic/EC-IPOMS_SDD_v0.7.6_Revised.docx) now incorporates the current design in the original course format. [SDD/RTM alignment](SDD_RTM_ALIGNMENT_v0.7.6.md) records the completed SDD work and the separate RTM/RDM status; academic acceptance remains pending.

No GitHub repository was published, deployed application changed or real owner account created by this source release. Follow the [manual GitHub guide](GITHUB_UPLOAD_v0.7.6.md) for the known repository, and the checked updater on the actual host. The teacher's intended “RDM” document still needs its full course-specific name confirmed.

## Verification

The current [verification record](VERIFICATION_v0.7.6.md) identifies fresh native service, HTTP, DOM, CSS, deployment and upgrade evidence. Tests use synthetic data and disposable fixtures. Live SMTP delivery, native browser behavior, the hosting Mac, MySQL backup/restore and external URL availability remain target-environment checks.
