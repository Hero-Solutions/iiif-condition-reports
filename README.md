# IIIF Condition Reports

IIIF Condition Reports is a Symfony application for creating and managing condition reports for cultural heritage objects. Objects can be imported from a DataHub, linked to projects and documented through quick or detailed reports.

## Requirements

- PHP 8.2 or newer
- Composer
- MariaDB 10.6 or a compatible MySQL version
- PHP extensions `ctype`, `curl`, `gd`, `iconv` and `simplexml`

## Microsoft Entra SSO

See [docs/sso-entra.md](docs/sso-entra.md) for the Entra app registration, Ansible configuration and user-management procedure.
Set `LOCAL_LOGIN_ENABLED=0` to disable local login, password reset and local user creation.

For photo and document uploads up to 50 MB, the repository contains `public/.user.ini`. Verify the same `upload_max_filesize=50M` and `post_max_size=55M` limits in the web server configuration when `.user.ini` files are disabled.
Set `IMAGE_DOWNLOAD_CA_FILE=config/cacert.pem` in `.env` to use the included Mozilla CA bundle. Leave the value empty to let PHP/cURL use its system trust store.
`SESSION_LIFETIME` controls the session duration in seconds. Configure `MAILER_DSN`, `MAIL_FROM` and `FEEDBACK_EMAIL` to enable password-reset and feedback emails.

## Manual object creation

Manual object creation is enabled by default, including when the setting is absent.
Set `MANUAL_OBJECT_CREATION_ENABLED=0` in `.env` to hide the creation links and deny
both GET and POST requests to the creation page. Set it to `1` to enable it again.
Editing existing objects and importing from the Datahub remain available.
Ansible manages this flag through `condition_reports.manual_object_creation_enabled`
(boolean, default `true`).

## Datahub measurements

For the first deployment, replace only the `vdimensions` view from
`tmssync/schema.sql`. Install `Datahub-Fixes/datahub.kmska.be.fix`, rebuild the
KMSKA export including the dimensions cache and republish the records. Deploy
the report changes and run a full `php bin/console app:datahub:harvest`. This
also upgrades existing drafts. No report database schema migration is needed.

The public export keeps one LIDO set per axis. Only reviewed descriptions
with both TMS visibility flags set get an optional `qualifierMeasurements`.
To approve an additional wording, add the exact text to the view and repeat
the export. Never pass through free-text notes.

The report harvest groups axes by extent, display text and qualifier within
each object. Structured measurements take priority. Plain H × W (× D) text
with a unit can fill missing axes. Lengths use cm and weights use kg. A zero
stays in the source record and leaves an editable field in the report.
`Dagmaat` never supplies a missing unframed size.

The first group describes the work. Direct LIDO whole-to-part links supply
separate groups by local TMS inventory number. A missing child keeps its number
and editable fields. Measurements recorded on the parent stay there. We cannot
distinguish registrations with identical public fields or infer which linked
object a free-text part description belongs to.

After harvest, active reports refresh their source values. Selected imports
also refresh parents of the selected parts. Finalized and archived reports
keep their snapshots. The server accepts edits only to missing values.
Unmatched or conflicting manual input stays visible for review. Old drafts
lack field provenance, so values identical to the previous import are treated
as imported during conversion. Check older drafts with manual corrections
or manually numbered parts after the first harvest.

Offline tests cover the import and updates in `tests/datahub_measurements.php`,
the editor and documents in `tests/report_measurements.php`, and dynamic
parts in `tests/report_measurement_parts.js`.

## Historical main images

On the first main-image annotation, the application stores only the original IIIF URLs
in the database. The browser supplies the already resolved per-canvas image-service
URLs. Neither saving annotations nor preserving history during a Datahub sync downloads
metadata or image bytes, or creates image files. Canvas order, annotation coordinates
and individual stroke widths are preserved.
When the Datahub manifest URL or image-service URL changes, annotated reports keep their
original URLs in the editor, preview, PDF, zoom viewer and report list. A follow-up that
inherits active main-image annotations keeps their original image URLs and canvas order.
Reports without active main-image annotations use the current image when created.
Annotations on extra photos or frame sketches do not pin the main image.
Previous annotated images appear under **Vorige hoofdafbeeldingen** on the object page,
with the date the sync detected the change. This is not a restoration date.
Existing annotations without URL history retain their previous source URLs before sync
changes the source. The remote IIIF service remains responsible for the image bytes;
replacing pixels at the same URL is not detectable from URL history.
A stale editor page cannot save a drawing onto a different image; it asks for a reload.

This uses the existing tables from migration `Version20261014120000`; the switch to
URLs requires no new migration. Existing local-file references remain readable; no
stored files are deleted automatically. PDF generation can temporarily fetch a bounded
IIIF preview for embedding, independently of annotation saving.
The operator deploys the changed PHP, JavaScript and Twig files together, refreshes
the Symfony cache and reloads the browser. The viewer asset versions have been bumped.
Offline checks: `tests/main_image_history.php`, `tests/datahub_object_sync.php`,
`tests/report_annotation_eraser.js` and `tests/report_image_viewer.js`.

For an annotation POST that returns HTTP 500, inspect **Network > Response** in the
browser. Errors caught during
saving return `annotation_save_failed` with the failed stage, exception type, code,
filename and line. Database errors also include `sqlState`. Exception messages, SQL,
URLs and trace arguments are excluded. Validation and stale-image responses keep
their existing status. Failures before the controller and fatal process termination
are outside this handler. No production action is performed by the diagnostic tests.

## Installation

1. Copy `.env.sample` to `.env` and configure the database, application URL and DataHub URL.
2. Install the PHP dependencies:

   ```bash
   composer install
   ```

3. Create and initialise the database:

   ```bash
   php bin/console doctrine:database:create --if-not-exists
   php bin/console doctrine:migrations:migrate --no-interaction
   ```

4. Create an administrator:

   ```bash
   php bin/console app:user:create admin@example.com "Administrator" "change-me" --admin
   ```

Configure the web server with `public/` as its document root. The application must be able to write to `public/uploads/objects/` and `public/uploads/reports/`; keep those directories persistent between deployments. Uploaded photos, IIIF images and external image URLs are stored locally with a generated thumbnail.

## Main commands

Daily TMS loan/exhibition import: see [setup, mapping and scheduling](docs/tms-sync.md).

```bash
php bin/console app:datahub:harvest
php bin/console app:datahub:list-object-types
php bin/console app:tms:sync
php bin/console app:user:create
php bin/console app:user:password
```

## License

This project is licensed under the GNU General Public License version 3. See [LICENSE](LICENSE).

`config/cacert.pem` is the [curl CA extract from Mozilla](https://curl.se/docs/caextract.html) and is distributed under MPL 2.0.
