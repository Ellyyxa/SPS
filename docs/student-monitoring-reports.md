# REPORT-3: restricted student monitoring

## Features

The existing aggregate reports remain at /admin/reports. Select **Student Monitoring** for
/admin/reports/students. The list provides name, student ID, programme, course, semester
and represented-date check-in counts. Search by name/ID and combine academic filters.
The student list is paginated at 15 rows; individual category history at 20 rows.

Individual previews include basic identification, selected inclusive Malaysia-local dates,
recorded check-in days, calendar-day participation, all five category counts, descending
represented-date history, and current status of tasks due in the selected period.
Default period is 30 days through Malaysian today; maximum range is five years.
No missing emotion values, completion timestamps, diagnoses or emotional risk scores are invented.

The report uses current academic fields, not historical enrollment. Its check-in percentage
means recorded days / calendar days, not required attendance or compliance.
Task completion means currently completed / tasks due in the range, not historical completions.

## Authorization and college approval dependency

Current admins already have category-history and student-account access in SPS.
The new preview gate checks both the authenticated role and the current stored role.
Students cannot access these admin pages, including their own report.
Targets must be current student accounts, and must match supplied cohort/search filters.

**Identifiable export is disabled in production for every account.**
The independently enforced export-identifiable-student-reports gate always returns false.
It is NOT equivalent to access-student-support. A support authorization cannot unlock exports.
No permissions table, grant, role, environment toggle or administrator bypass has been introduced.
The controller's shared dataset service rejects print/Excel export before reading the selected
student report, and the workbook builder also checks the gate to prevent direct builder bypass.

Production print/Excel links are disabled with an explanation. Their reviewed implementation
is prepared behind this closed gate for a future approved policy and permission mechanism.
Tests narrowly replace the gate only for synthetic SQLite test users to verify layout/data.

College decisions before activation:
- Which staff can export identified category histories and which students they may cover.
- Appropriate purpose, student privacy notice, disclosure approval and access logging.
- Retention, secure storage, sharing, revocation and secure deletion of exported files.
- Any requirement for additional consent or restrictions beyond existing admin preview access.

Do not enable exports simply by reusing support access or changing the gate to role=admin.
No grant administration or activation workflow is included in REPORT-3.
A browser can manually print/copy any visible preview; the closed export gate is not a promise
to prevent an already authorized viewer from reproducing screen content.

## Prepared print and workbook

The individual print route uses the shared standalone REPORT-2 print layout and the same
validated report service. It excludes application navigation, email, private mood notes,
passwords and task descriptions. Full export history is bounded by the five-year date cap
and the unique user/date constraint; it is not limited to the current preview page.

The prepared real XLSX contains:
1. Student Summary: KVKS context, permitted identification, period, participation, timestamp and definitions.
2. Emotion History: represented calendar date and category, descending.
3. Emotion Distribution: all five category counts.
4. Task Statistics: current status counts, completion percentage and the due-date definition.

Text, including formula-like names/IDs/course labels, is written explicitly as strings.
Dates use numeric Excel dates with dd mmm yyyy formatting. Rates use fractional numeric values
and 0.0% formatting. Sheets have lavender headers, readable wrapped columns, frozen headers,
A4 landscape print areas fitted to one page wide, repeated headings and page-number footers.
Shared aggregate worksheet formatting also receives print headers and page setup, without changing metrics.

## Empty and zero reports

Individual previews distinguish:
- No recorded emotion history at all.
- Existing represented-date history entirely outside the selected dates.
- No tasks due in the selected period.

Aggregate empty-state copy explicitly calls out cohort/represented-date/due-date filtering.
A zero is not proof of a chart or query defect. The original screenshot was not supplied with
exact filter parameters, so its specific cause cannot be conclusively reconstructed.
A separate read-only anonymous development count check found existing records outside the default
period and fewer than five current-period mood participants, consistent with date exclusion
and REPORT-2 emotion-distribution withholding. No real records or notes were exported.

## Verification / browser acceptance

All successful print and workbook test cases use synthetic data in guarded SQLite :memory:.
No real-user identifiable export or real account mutation is part of testing.

1. As admin, open Admin Reports -> Student Monitoring at desktop and mobile widths.
2. Combine search, SVM/DVM, course, semester and dates. Check pagination retains filters.
3. Select a student; confirm identification, calendar-day denominator and date-sorted history.
4. Check both empty states and current task due-date definitions.
5. Confirm individual Print/PDF and Excel controls are disabled, and direct export URLs return 403.
6. Confirm support access does not authorize these exports and students cannot access any monitoring URL.
7. Check existing aggregate print/XLSX remain available to admins and retain suppression.
8. After a separately approved permission implementation, repeat scoped individual print/XLSX browser acceptance.

Manual browser rendering and an institutional permission rollout remain outstanding.
No migration, data normalization, fixture, reminder, gamification or support-workflow change is required.

## Completed verification

- Focused REPORT-1/2/3 tests: **60 passed, 647 assertions**.
- Full guarded SQLite suite: **867 passed, 6,062 assertions**, exit 0.
- PHP and compiled Blade syntax checks passed.
- Scoped whitespace and the four admin route/middleware checks passed.
- Frontend build passed with the pre-existing runtime-background URL warning.
- Successful identifiable print/XLSX tests used only synthetic SQLite users and a test-only, student-specific gate.
- No production export permission was enabled and no real identifiable student report was exported.
- Anonymous development counts were inspected with a MySQL READ ONLY transaction; no real business records changed.
- No migrations, new dependencies, private configuration changes, isolated-environment synchronization, commits or pushes.
- Actual browser/print-dialog/Excel-desktop acceptance remains unverified.

## Files introduced or changed in REPORT-3

- app/Http/Requests/StudentMonitoringRequest.php
- app/Http/Controllers/StudentMonitoringController.php
- app/Services/StudentMonitoringReport.php
- app/Services/IndividualReportWorkbook.php
- app/Services/AdminReportWorkbook.php
- app/Providers/AppServiceProvider.php
- routes/web.php
- resources/views/admin/reports/monitoring.blade.php
- resources/views/admin/reports/individual.blade.php
- resources/views/admin/reports/partials/individual.blade.php
- resources/views/admin/reports/partials/monitoring-filters.blade.php
- resources/views/admin/reports/index.blade.php
- resources/views/admin/reports/print.blade.php
- resources/views/admin/reports/partials/report.blade.php
- tests/Feature/StudentMonitoringReportsTest.php
- docs/student-monitoring-reports.md
- docs/admin-reports.md
