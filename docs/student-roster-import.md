# Student roster import and KVKS onboarding

## Preparing the roster

1. Obtain KVKS authorization for the roster, the operator and the source of student IDs and individual institutional mailboxes. Verify programme, course and semester labels with the records owner. The current import has no class or cohort mapping.
2. Open **Admin → Student Accounts → Import Students** and download a template. Keep the six fields `student_id`, `name`, `email`, `programme`, `course`, and `semester`.
3. Use UTF-8 for CSV. In Excel, paste values into one sheet and enter student IDs as text to preserve leading zeros. Select SVM or DVM. Each file can contain 250 student rows and must be no larger than 1 MiB. Keep XLSX cells within the first 1,000 rows and 32 columns.
4. Review the proposed accounts against the source. Duplicate rows count as invalid. Every repeated ID or email is flagged. Correct rejected rows in the source and upload a fresh preview. Preview access expires after ten minutes. Keep source and diagnostics within approved storage.

## Creation and activation

1. Confirm the proposed accounts only after checking each mailbox. A successful confirmation creates only eligible rows in one transaction. If a duplicate appears during the write, the entire batch rolls back and needs a fresh preview.
2. Each created student starts in **Pending Activation**. SPS tries to send an individual one-hour activation link after the batch commits. The summary reports transport acceptance and links to students whose invitations could not be sent. Transport acceptance does not guarantee inbox delivery. Invite only in batches the mail transport and web request timeout can support.
3. The student opens the link in a browser with JavaScript enabled and sets their own password. The one-use link is consumed when the password and **Active** status are saved together. The student then signs in. The separate email verification timestamp remains unchanged.
4. If an invitation fails, expires, or needs a replacement, check the student account and mailbox, then use **Send activation invitation** on the student record. Issuing a replacement after the one-minute cooldown invalidates the previous link, even if delivery fails. Correcting a pending student's email revokes the old link. Pending students remain blocked from ordinary sign-in and password recovery. Existing active accounts continue through regular sign-in and recovery.

## Deployment and acceptance

1. Obtain separate authorization before applying the included migration to a development database. Back up the target and verify unique indexes on users' email and student ID. Run the migration before serving this application version. Existing users default to Active, and activation tokens use their own table. Resolve pending accounts before any rollback that removes the new state.
2. Keep live import disabled until acceptance is signed off. For isolated browser acceptance use a disposable database and a test SMTP sink with synthetic addresses. Production requires an HTTPS `APP_URL`, debug mode off, a direct approved SMTP mailer, and no request-body, mail-body, or link-tracking logs for activation. The activation URL uses a fragment so the token does not travel in HTTP request URLs. Ensure the mail gateway preserves fragments.
3. Set `STUDENT_ACTIVATION_MAILER` to the approved named SMTP mailer and `STUDENT_IMPORT_ENABLED=true` only in the authorized environment. Apply normal configuration-cache deployment steps. The Laravel scheduler purges abandoned private previews and expired activation tokens.
4. In the isolated browser environment, verify CSV/XLSX preview, confirmation, pending login and reset refusal, received link, activation, link reuse refusal, and subsequent login. Test an expired link, delivery failure, and Admin resend. Check legacy login and manual creation. Reconcile the confirmed count against Student Accounts before using actual records.
