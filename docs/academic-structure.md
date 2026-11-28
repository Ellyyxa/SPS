# Academic structure foundation

`config/academic.php` defines the existing SPS programme values and display labels
(SVM and DVM). It is not an official KVKS course catalogue. Forms and programme
validation consume this configuration. Do not infer programme from course or ID.

Registration now requires an explicit programme selection. Existing registration
clients must submit `programme`; existing stored accounts are not backfilled.
Course and semester remain text fields with no programme mapping or fixed range.
Admin updates preserve unchanged legacy, null, blank and whitespace values through
the existing exclusion logic. Legacy programme options remain selectable.

Academic filters continue to describe current student accounts. Updating current
academic information can change the cohort containing older moods; the system
does not record historical enrollment. Do not present these as historical cohorts.

## College decisions still required

- Official programme/course terminology, codes, labels and relationships.
- Valid semester definitions per programme, including training terms.
- Class naming conventions, uniqueness scope and who maintains them.
- Whether class membership changes each semester or academic year.
- Whether historical membership must be retained with effective dates.
- Handling transfers, renamed/retired offerings and legacy academic values.

No class field, class options, lookup tables or migrations are introduced here.
If historical class analytics are required, agree on effective-dated membership
before adding a mutable class value to user accounts. Do not normalize existing
data automatically. Future catalogue changes need an explicit compatibility plan
for legacy values, saved filter URLs and the current-cohort analytics tests.
