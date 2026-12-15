# Demo presentation banner and synthetic notifications

## Presentation banner

The full-width synthetic-data banner is controlled independently from Demo Mode:

```dotenv
SPS_DEMO_MODE=true
SPS_DEMO_BANNER_VISIBLE=false
```

With the banner hidden, the interface still shows a small **Demo** badge. Demo Mode remains active: authentication and data-safety guards, synthetic ownership checks, and delivery restrictions are unchanged. Printed reports and spreadsheet exports retain their explicit synthetic-data labels.

Restore the full safety banner after the presentation:

```dotenv
SPS_DEMO_MODE=true
SPS_DEMO_BANNER_VISIBLE=true
```

The setting defaults to visible when omitted. It is an environment configuration value, not a public UI control. Apply environment changes through the approved deployment configuration process and refresh cached Laravel configuration as part of that process; do not edit `.env` in source control.

## Synthetic in-app notifications

The notification generator is separate from ordinary email, queue, broadcast, SMS, WhatsApp and webhook delivery. It writes only database rows for the active `sps-six-month-synthetic-v1` dataset, with no delivery dispatch.

Preview is read-only:

```sh
php artisan sps:demo-notifications
```

After the additive notification-ownership migration has been reviewed and applied to the intended demo database, an authorized operator can apply from an interactive terminal:

```sh
php artisan sps:demo-notifications --apply --confirm
```

Type this exact phrase at the prompt:

```text
APPLY SPS SYNTHETIC DEMO NOTIFICATIONS V1
```

The command refuses an inactive or incomplete activity dataset, unrelated student notifications, partial manifests, and repeated or unexpected ownership. Repeating a completed run is idempotent. Twenty fictional notices are spread across June–November 2026, four per reserved synthetic student. They use the existing `admin` in-app notification type, have no Admin sender identity or broadcast, and label their content as synthetic examples.

Cleanup uses the existing exact-dataset preview and confirmation flow:

```sh
php artisan sps:demo-data --cleanup=<active-dataset-uuid>
php artisan sps:demo-data --cleanup=<active-dataset-uuid> --apply --confirm
```

The cleanup prompt requires `CLEAN SPS SYNTHETIC DATASET <active-dataset-uuid>`. Its preview reports exact manifested tasks, moods, and notifications. Cleanup removes only those owned rows and retains user accounts. The ownership migration refuses rollback while owned notifications remain; clean the dataset through the guarded flow first.

This stage changes local source and isolated tests only. It does not apply the migration or generate notices in any persistent database. A separate reviewed deployment stage is required before using the new notification command in a hosted environment.
