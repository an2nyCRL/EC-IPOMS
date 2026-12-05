# Submission status — EC-IPOMS v0.7.6

Prepared 4 December 2026. This is a preparation record, not a claim that the teacher has accepted or executed the system.

| Required item | Available evidence | Remaining step |
| --- | --- | --- |
| GitHub repository | [an2nyCRL/EC-IPOMS](https://github.com/an2nyCRL/EC-IPOMS), created for the reviewed v0.7.6 source, dependency lock, setup/update guides, automated tests and private-file exclusions | Follow [manual upload](GITHUB_UPLOAD_v0.7.6.md), record the successfully pushed commit SHA and confirm the teacher can open the source files. This handoff does not perform a GitHub push. The source-code address is separate from the deployed POS URL. |
| Deployed URL | Docker/Tailscale startup and status procedures for the existing installation | Read the current URL from the hosting Mac, apply the current update and test the actual URL from another device. A recovered older hostname is not treated as the current address. |
| Software Design Document (SDD) | [EC-IPOMS_SDD_v0.7.6_Revised.docx](academic/EC-IPOMS_SDD_v0.7.6_Revised.docx), updated in the original course format and reviewed page by page | Review as a group and submit the current document; adviser approval and deployment acceptance remain separate. The embedded Section 9 traceability is current; this does not reissue the external course RTM. |
| RTM or RDM | Recovered `ENGGSF2_RTM_Checklist_EC-IPOMS_v0.6.2_Revised.docx` | Confirm whether “RDM” means this Requirements Traceability Matrix or another course document, then update the required original template. Do not invent teacher review signatures or mark manual deployment checks as completed. |

## Teacher access

Use the [owner account procedure](OWNER_ACCOUNTS_v0.7.3.md) to prepare access, then follow the [teacher testing guide](TEACHER_TESTING_v0.7.6.md).

The teacher needs an individual owner account on the evaluation installation to test owner-only features. On a fresh installation, designate her mailbox during setup and let her finish first-owner registration. On an existing evaluation installation, an owner can invite her through **Staff access → Owners**. Have her complete acceptance and set her own password before handing in the final links; an invitation expires after five minutes, while the resulting account remains available for later sign-in.

Employees can self-register but await role approval. Public visitors cannot freely become administrators of an already owned café. Owner deactivation/demotion retains attribution and requires another usable active owner to remain.

## Evidence to record on the host

After installing this release, record the actual source commit, application version, real deployed URL, host, browser/device, test date, expected result and observed result. Use [Teacher testing](TEACHER_TESTING_v0.7.6.md) for the manual flow. Mark any failed or unexecuted item accurately.

The saved local URL and a successfully started container do not establish external availability. Keep the host, Docker, tunnel and network operating during the teacher's evaluation, and verify the submitted address from another device. Keep credentials and private configuration out of GitHub, the SDD and the matrix.

SMS is outside the current scope. Its historical migration remains only for safe upgrades; there is no SMS registration, recovery screen, delivery worker in the active profiles or required provider setup.
