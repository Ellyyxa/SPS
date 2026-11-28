# REPORT-2: aggregate reports and dependency remediation

## Usage

Open **Admin Reports** in the existing admin navigation, or /admin/reports.
Choose Overall Student Report or Programme / Course / Semester Aggregate Report.
Select inclusive Malaysia-local dates and optional cohort filters, then select **Preview report**.
Cohort reports require at least one programme/course/semester filter.
The default is the last 30 days, ending today in Asia/Kuala_Lumpur; the maximum range is five years.

Print / Save as PDF opens a standalone, print-friendly report. Select the print button and
choose Save as PDF in the browser dialog. No server PDF library is installed.
Download Excel returns a real XLSX workbook containing:
Report Summary, Emotion Distribution, Task Statistics, and Filters and Report Metadata.

The previous /admin/productivity REPORT-1 page remains available as Task Monitoring.
REPORT-3 adds a separate restricted Student Monitoring preview. Identifiable print/Excel exports remain disabled pending college-approved authorization; see student-monitoring-reports.md.

## Definitions and privacy

- The denominator is current matching student accounts, not historical enrollment.
- Period participants are distinct matching students with at least one represented mood date in the range.
  Multiple entries by one student count once toward participation but each counts in distribution.
- Task metrics describe tasks **due in the period**, grouped by their **current status**.
  Current completion percentage is completed tasks divided by total due tasks.
  Neither updated_at nor created_at is represented as a historical completion timestamp.
- The preview, print and workbook use the same validator and aggregate service.
  All report numbers are regenerated for each request. Later records or account changes may affect exports;
  these are live reports, not persisted immutable snapshots.
- Only SQL aggregates enter report data. No student name/email/ID, mood note, task title or task description is selected.
  The normal preview application shell still identifies the signed-in administrator; print and XLSX do not.
- Cohorts of 1–4 have all activity metrics withheld. The entire emotion distribution is also withheld
  if only 1–4 students participated. Withheld is not zero; no per-student drill-down is offered.
  The threshold is a minimum technical safeguard, not formal statistical anonymization.
  Overlapping repeated filters can still permit inference; college disclosure/release policy remains a dependency.
- All export/filter labels are explicit string cells, preventing spreadsheet formula injection.
- Preview, print and downloads remain under auth, verified and role:admin middleware, with private no-store responses.
- Missing check-ins do not imply distress. No diagnosis, risk score or student ranking is generated.

## Security dependency update (2026-11-27)

Composer dry run reviewed before applying. Commands used the PHP 8.4.25 executable and
--no-scripts --no-plugins --with-dependencies --minimal-changes.
No platform requirements, security checks, package exclusions or major-version limits were bypassed.
The existing laravel/framework ^13.8 constraint is retained.

| Package | Before | After |
|---|---|---|
| laravel/framework | 13.23.0 | 13.44.1 |
| laravel/prompts | 0.3.21 | 0.3.28 |
| league/commonmark | 2.8.3 | 2.10.10 |
| league/flysystem | 3.35.2 | 3.36.0 |
| symfony/http-foundation | 8.1.1 | 8.1.12 |
| symfony/http-kernel | 8.1.1 | 8.1.12 |
| symfony/mailer | 8.1.1 | 8.1.12 |
| symfony/mime | 8.1.0 | 8.1.12 |
| symfony/routing | 8.1.0 | 8.1.12 |

Laravel Prompts is the only additional transitive update: the new framework requires ^0.3.25.
PhpSpreadsheet remains 5.12.0. Its approved initial installation added:
phpoffice/wmf 0.2.1, markbaker/complex 3.0.2, markbaker/matrix 3.0.1,
and maennchen/zipstream-php 3.2.2, without updating existing packages.

All 31 original advisories are absent from the post-update Composer audit (exit 0).
The table below records original Composer advisory IDs/severity and the fix boundary for the
installed major line from the advisory ranges. It is not a claim that every affected
component or optional feature was reachable in SPS.
For inclusive upper bounds, the first patch is the next published fix (e.g. Flysystem 3.35.3
and CommonMark 2.10.2, verified against their published advisories).
Where Composer did not supply severity, "not supplied" is retained rather than guessed.

| Package | Advisory / CVE | Severity | First fix on current line | Source |
|---|---|---|---|---|
| laravel/framework | PKSA-yxbx-3c9s-cjt9 / CVE-2026-128083 | low | 13.40.0 | [Advisory](https://github.com/advisories/GHSA-63hm-g96r-2m2q) |
| laravel/framework | PKSA-b41t-wbzk-9q51 / CVE-2026-114509 | critical | 13.27.0 | [Advisory](https://github.com/advisories/GHSA-f9x3-7vq9-cph6) |
| laravel/framework | PKSA-4hy6-m98j-dz9f / CVE-2026-114508 | medium | 13.27.0 | [Advisory](https://github.com/advisories/GHSA-5wcm-3v2w-8362) |
| laravel/framework | PKSA-d5tc-s1qs-h781 / CVE-2026-102279 | low | 13.30.0 | [Advisory](https://github.com/advisories/GHSA-jh5r-qr3c-85q8) |
| league/commonmark | PKSA-m2dq-1fhr-29b1 | medium | 2.10.2 | [Advisory](https://github.com/advisories/GHSA-97jj-33gv-5xf9) |
| league/commonmark | PKSA-m4t9-vsgq-8khn | high | 2.10.2 | [Advisory](https://github.com/advisories/GHSA-3q6v-r5mr-hxv8) |
| league/commonmark | PKSA-zyf5-hrxv-hrd7 | high | 2.10.0 | [Advisory](https://github.com/advisories/GHSA-8rr7-cvq3-gmfh) |
| league/commonmark | PKSA-nv44-1b4d-6gjg | high | 2.9.1 | [Advisory](https://github.com/advisories/GHSA-jjv6-8j6v-6j52) |
| league/commonmark | PKSA-kr3s-894t-g5w2 | high | 2.9.1 | [Advisory](https://github.com/advisories/GHSA-f8fg-pg57-v4j8) |
| league/commonmark | PKSA-9q1p-3s19-bp1q | high | 2.9.1 | [Advisory](https://github.com/advisories/GHSA-j8pm-gj4c-rq4x) |
| league/commonmark | PKSA-5mzr-szzf-z6cn | medium | 2.9.0 | [Advisory](https://github.com/advisories/GHSA-mj63-m3rc-8ppr) |
| league/commonmark | PKSA-cqd6-fg4n-nxpf | high | 2.9.0 | [Advisory](https://github.com/advisories/GHSA-mh25-x5hq-wrqp) |
| league/commonmark | PKSA-1q6p-sqkj-8mmj | high | 2.9.0 | [Advisory](https://github.com/advisories/GHSA-jfm3-95jq-q3rf) |
| league/commonmark | PKSA-mc58-w91n-f5gv | high | 2.9.0 | [Advisory](https://github.com/advisories/GHSA-g2gp-3wwq-f4ph) |
| league/commonmark | PKSA-t21r-vtr5-3mdz / CVE-2026-71488 | high | 2.9.0 | [Advisory](https://github.com/advisories/GHSA-2q4p-g7hv-5rgv) |
| league/commonmark | PKSA-scnn-p8mm-jbft / CVE-2026-71478 | medium | 2.8.4 | [Advisory](https://github.com/advisories/GHSA-29pj-957v-52mc) |
| league/flysystem | PKSA-w9tt-7782-78jx / CVE-2026-102601 | low | 3.35.3 | [Advisory](https://github.com/advisories/GHSA-cxf4-7mrp-vvpr) |
| symfony/http-foundation | PKSA-nxjs-s6hn-vb6m / CVE-2026-121619 | not supplied | 8.1.11 | [Advisory](https://github.com/symfony/symfony/security/advisories/GHSA-xg2q-4rrq-657q) |
| symfony/http-foundation | PKSA-7b9s-mkdg-qfhs / CVE-2026-133748 | not supplied | 8.1.11 | [Advisory](https://symfony.com/cve-2026-133748) |
| symfony/http-foundation | PKSA-qgp8-6q73-5w6n / CVE-2026-135802 | not supplied | 8.1.11 | [Advisory](https://symfony.com/cve-2026-135802) |
| symfony/http-foundation | PKSA-mfk7-7n9q-vfyt / CVE-2026-135801 | not supplied | 8.1.11 | [Advisory](https://symfony.com/cve-2026-135801) |
| symfony/http-foundation | PKSA-24ph-xkrh-y79j / CVE-2026-118514 | not supplied | 8.1.11 | [Advisory](https://symfony.com/cve-2026-118514) |
| symfony/http-foundation | PKSA-xmwy-rmx5-m7h4 / CVE-2026-108082 | high | 8.1.7 | [Advisory](https://symfony.com/cve-2026-108082) |
| symfony/http-kernel | PKSA-k1tg-4k6j-w4xf / CVE-2026-133743 | not supplied | 8.1.12 | [Advisory](https://symfony.com/cve-2026-133743) |
| symfony/http-kernel | PKSA-3gxv-7xhq-mgmz / CVE-2026-123339 | not supplied | 8.1.11 | [Advisory](https://github.com/symfony/symfony/security/advisories/GHSA-wg5q-m2ww-f3c9) |
| symfony/mailer | PKSA-vqxj-j8fm-1q3k / CVE-2026-133751 | not supplied | 8.1.12 | [Advisory](https://symfony.com/cve-2026-133751) |
| symfony/mailer | PKSA-9r8k-3vgs-8f3v / CVE-2026-133755 | not supplied | 8.1.12 | [Advisory](https://symfony.com/cve-2026-133755) |
| symfony/mime | PKSA-wtxr-p26d-nn42 / CVE-2026-45070 | medium | 8.1.10 | [Advisory](https://symfony.com/cve-2026-45070) |
| symfony/routing | PKSA-pbtx-4qgh-mmkh / CVE-2026-133746 | not supplied | 8.1.12 | [Advisory](https://symfony.com/cve-2026-133746) |
| symfony/routing | PKSA-2vy6-qchn-f13r / CVE-2026-133754 | not supplied | 8.1.12 | [Advisory](https://symfony.com/cve-2026-133754) |
| symfony/routing | PKSA-y8c5-1b7f-r1gj / CVE-2026-118516 | not supplied | 8.1.11 | [Advisory](https://symfony.com/cve-2026-118516) |

The critical TokenGuard issue is patched from Laravel 13.27.0; installed 13.44.1 includes this
and the later fixes. No application authentication behavior was rewritten for this remediation.
Existing test-helper PSR-4 warnings during optimized autoload generation were not changed.

## Verification and browser acceptance

Automated checks use only the existing guarded SQLite :memory: configuration.
The base TestCase checks resolved configuration before RefreshDatabase traits.
No MySQL migration or real application-data operation is required.

Browser acceptance on an independently approved runtime:
1. Log in as an admin; open Admin Reports at desktop, tablet and mobile widths.
2. Preview the overall report, then combined SVM/DVM, course and semester filters.
3. Check dates, cohort denominator, five category rows and current-task definitions.
4. Open print preview, check A4 page breaks and Save as PDF.
5. Download and open XLSX; compare all four sheets with unchanged preview data.
6. Check empty ranges, small-cohort suppression and invalid range feedback.
7. Confirm guests and student accounts cannot access any of the three report routes.
8. Confirm individual reports remain unavailable and no private notes or student identity appear in output.

Browser rendering, MySQL acceptance and production rollout remain separate from automated SQLite checks.
Do not copy these dependency changes into demo, acceptance or scratch without their own review:
their runtime/lock-file pins intentionally remain independent.

## Recorded verification result

Final full guarded SQLite suite: **846 passed, 5,853 assertions**, exit 0.
Focused REPORT-1/REPORT-2 run before the final two edge-case tests: **37 passed, 427 assertions**.
The final full suite includes the added malformed-input redisplay and range-endpoint cases.
Composer validation, platform requirements and locked security audit passed (zero advisories).
PHP syntax, compiled report Blade syntax, print-script JavaScript syntax, scoped whitespace checks
and the three routes' auth/verified/role:admin middleware checks passed.
Vite build passed. Its existing runtime-background URL warning is non-blocking; the referenced
public/images/sps/forest-background.png file exists.
Manual browser print/PDF and Excel desktop rendering have not been executed.
No MySQL operation, migration, external mail delivery or isolated-environment synchronization was performed.
