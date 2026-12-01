# GRACe Local CI/Test Suite

This repository includes a manual CI testing suite designed to be run locally (WSL/Linux) to verify critical functionality and compliance requirements.

## ⚠️ Prerequisites

To run the full suite, you must have the following installed in your local environment:

*   **PHP 8.1+** (CLI)
*   **PHP SQLite3 Extension** (`php-sqlite3` or similar)
*   **Bash** (for the runner script)

**Note:** If you see `Database error: could not find driver`, you are missing the PHP SQLite3 extension.
Install it via: `sudo apt-get install php8.1-sqlite3` (adjust for your PHP version).

## How to Run

Execute the master runner script from the repository root:

```bash
bash tests/run_ci.sh
```

GitHub runs the same suite on every pull request and every push to `main` (`.github/workflows/ci.yml`), inside the add-on's own image, so the tests see exactly the PHP that Home Assistant installs: only `pdo`, `pdo_sqlite` and `session` on top of PHP's core. A function that works on a dev PC but not in the add-on, like `ctype_digit()`, fails there even if it passes locally.

The shell checks (PHP syntax and duplicate script tags) fail the run when they find something. They used to set their failure flag inside a piped loop, which runs in a subshell, so a syntax error was printed and still passed. `tests/test_check_scripts.php` makes sure that can't happen again.

## What It Tests

### 1. Database Migrations (`tests/test_db_migration.php`)
*   **Fresh Install:** Verifies `init_db.php` can create a fresh database with all tables.
*   **In-Place Upgrade:** Simulates an older database (missing `upload_date`, `expiry_date` columns) and verifies `performMigrations()` correctly adds them without data loss.
*   **Schema Check:** Ensures `init_db.php` creates the expected modern schema.

### 2. Genetics Upgrade (`tests/test_genetics_upgrade.php`)
*   **Fresh installs:** the `Genetics` table has no Breeder or Genetic Lineage columns (they were removed in 1.1.0).
*   **Upgrading 1.0.x databases:** builds a database with the old schema, with the two fields filled in on some genetics and blank, empty or whitespace-only on others, then runs `performMigrations()`. The columns must be dropped while every genetics keeps its id and name, and every plant and flower entry keeps its genetics link (a careless table rebuild would wipe them through `ON DELETE SET NULL`). Foreign key and integrity checks must pass.
*   **Nothing typed is lost:** filled-in values are kept in `LegacyGeneticsDetails`; blanks are not.
*   **Safe to repeat:** a second run changes nothing, adding genetics and the stocktake reports keep working, and on SQLite older than 3.35 the columns are left in place instead.

### 3. Genetics Names (`tests/test_genetics_duplicates.php`)
*   **No near-duplicates:** "cultivar b", "  CULTIVAR B ", "CultivarB" and a tab in the middle are all recognised as the existing "Cultivar B" (the old check was an exact match, so they went in as extra genetics and split the reports). Accented capitals are handled without `mbstring`, which the add-on image doesn't have.
*   **Duplicates point at the original:** the result carries the existing genetics' id and name, so a form can select it.
*   **Tidy and sane:** extra spaces are removed before saving, and blank or over-long names are refused.

### 4. Quick Add (`tests/test_quick_add.php`)
*   **Wiring:** Receive plants and Record dry weight load `js/quick_add.js`, and put "+ Add new genetics…" at the bottom of the genetics list once it has loaded. The pop-up posts to `handle_quick_add_genetics.php`, which saves through `addGenetics()` (so near-duplicates are caught) and answers in JSON.
*   **Safe:** relative URLs only (Home Assistant ingress), and everything shown in the pop-up is escaped.
*   **In the browser (manual):** a new name is added in alphabetical order and selected, a near-duplicate selects the existing genetics, Cancel restores the previous choice, and anything already typed on the page is kept.

### 5. Permission Logic (`tests/test_permissions.php`)
*   **Directory Creation:** Simulates `ensureUploadDirectories()` in a temporary folder.
*   **Verification:** Asserts that all required subdirectories (`offtakes`, `sops`, etc.) are created and writable.
*   **Logic Check:** Verifies the script can handle creating parent and child directories permissions.

### 6. Harvest Safeguards (`tests/test_harvest_safeguards.php`)
*   **History can't be rewritten:** plants that have already left (sent, destroyed) can't be processed again, for example from a stale browser tab. They keep their status, date and company.
*   **All or nothing:** if any ticked plant can't take the action, the whole batch is refused and nothing changes. Drying plants can't be harvested again (that used to reset their harvest date).
*   **Nothing is guessed:** a mistyped action (it used to be recorded as Sent), a send without a company or to an unknown company, and plant ids that aren't numbers are all refused.
*   **Clear messages:** "Marked 1 plant as sent to Buyer Ltd." (it used to say "sended"), with the right singular or plural.

### 7. Flower Stock (`tests/test_flower_stock.php`)
*   **No going below zero:** a Subtract (Testing, Destroy, Send external or Other) of more than is on hand is refused with a message saying how much is recorded, and nothing is written. Shipping manifests already worked this way; manual entries didn't. Taking exactly what's on hand works, including weights like 0.1 + 0.2 g.
*   **One decimal place:** weights are grams to 0.1 g ("12.25" is refused, "12.50" is fine). Stock is compared at 0.1 g, so a balance with hundredths from an older version can still be cleared.
*   **Checked on the server:** unknown genetics, zero, negative or non-numeric weights, unknown types, reasons that don't go with the type, Other without an explanation, and Testing or Send external without a real company are all refused.
*   **Stored cleanly:** Other stores its explanation as the reason, and a company is only stored for Testing and Send external.

### 8. Stock On Hand and Entry Messages (`tests/test_entry_messages.php`)
*   **Say what happened:** receiving plants confirms "Added 12 Cultivar B plants. You now have 14 growing." (it used to say "Genetics received successfully"), and flower entries confirm the weight, genetics, reason, company and what's on hand now.
*   **Stock while you type:** `get_stock_on_hand.php` returns growing and drying plants and grams of flower for every genetics (`stockByGenetics()`). Receive plants and Record dry weight show it under the genetics list; the flower hint also shows the balance after the entry and turns red if a Subtract would take more than is on hand.
*   **Refusals:** receiving plants of an unknown genetics or with no count adds nothing.

### 9. Confirm Before Saving (`tests/test_confirm_entries.php`)
*   **Wiring:** Receive plants and Record dry weight show a `confirmAction()` summary (count and genetics; or weight, reason, company and what's on hand afterwards) and only submit after Confirm. Destroying flower gets the red button.
*   **Manual:** there's no JavaScript test runner, so see "Confirm steps" in the manual checklist below.

### 10. Entry Limits (`tests/test_entry_limits.php`)
*   **Whole plants:** receiving plants refuses "2.5", "1e3", text, zero and negatives (receiving used to turn "2.5" into 3 plants), and plant shipping manifests refuse part plants. One entry can add at most 1,000 plants (`GRACE_MAX_PLANTS_PER_ENTRY`), so a typo like 10000 adds nothing: NZ cultivators are small, and even the largest spreads bigger intakes over several days and people.
*   **Flower manifests:** grams to one decimal place, like every weight ("12.25" is refused), and the form steps in 0.1 g.
*   **Warning limits:** Administration → Entry warning limits saves whole-number thresholds in the `Settings` table (default 100 plants and 5,000 g; the page recommends about half of what one flower room usually holds). The plant limit can't go above the 1,000-plant cap. Bad values are refused and change nothing.
*   **Wiring:** Receive plants, Record dry weight and Generate Shipping Manifest hand the limits to the page, and above them the confirm pop-up shows a warning whose tick box must be ticked before Confirm works (`confirmAction()`'s `warning` option).

### 11. Saving Exactly Once (`tests/test_double_submit.php`)
*   **All or nothing:** a database trigger makes the third plant of a batch fail; receiving plants must report the error and leave none of the batch behind (it used to keep the plants inserted before the failure). With nothing failing, the whole batch goes in with one time stamp.
*   **No double taps:** `js/growcart.js` ignores further submits of a form that's already on its way (checked before any page's own handler, so no second confirm pop-up), and the confirm steps send through `submitOnce()`. Buttons are disabled only after the browser has read the form, so named submit buttons still send their value, and the Back button makes a page's forms usable again.

### 12. Recent Entries (`tests/test_recent_entries.php`)
*   **Receive plants:** one line per entry (a batch shares a time stamp), newest first, whatever has happened to the plants since, so the same batch entered twice shows up as two matching lines.
*   **Harvest / Destroy / Send:** one line per batch with its status and company, leaving out growing plants.
*   **Record dry weight:** every flower entry with its signed weight, reason, company, and the manifest number for manifest deductions.
*   **Shown safely:** dates appear as stored (NZ time) as day/month/year hours:minutes, only the requested number of lines are listed, and the pages escape what they show.

### 13. What's New (`tests/test_whats_new.php`)
*   **Reading the changelog:** every `## [x.y.z] - date` section of `grace_addon/CHANGELOG.md` is read in order, and the real file lists each version once, newest first (the newest must match `config.yaml`). Each section stops where the previous version starts and renders to HTML with headings, lists, bold and code, escaping everything else. Notes for several versions each get a "GRACe x.y.z, released ..." label, while one version's notes render exactly as before.
*   **New installs never see it:** the first run on an empty database records the current version as seen, and setting up the company afterwards doesn't change that.
*   **Upgrades see it once:** an install with company details or ledger entries from before What's new existed sees the latest notes. Once they're marked seen, nobody sees them again, on any device (it's stored in the `Settings` table as `whatsNewSeenVersion`). Only the current version can be marked seen.
*   **Catching up:** an install that last saw the version before gets just the newest notes. One that missed a version (skipped it, or nobody opened GRACe before the next update) gets every version's notes it hasn't seen, newest first, and nothing it has. An install from before What's new existed gets only the newest. Going back to an older version shows nothing, and a missing changelog shows nothing without an error.
*   **Wiring:** the footer adds the pop-up (and its script) only when there's something to show, closing it posts to `handle_whats_new.php`, Administration → What's new shows the notes on demand (including any nobody has seen yet), the Dockerfile copies `CHANGELOG.md` into the image, and `nav.php` doesn't leak its loop variables into pages.

### 14. Annual Stocktake Logic (`tests/test_annual_stocktake.php`)
*   **Opening balance:** Plants that left stock in any earlier year (destroyed / sent / legacy-harvested) must not appear in a later year's Start Amount.
*   **Year boundaries:** Activity timestamped on 31 December still counts in that year's columns.
*   **Status rules:** "Harvested - Drying" counts as active stock; flower balances reconcile start + in - out - destroyed = end.
*   **Harvested, not destroyed:** "Harvested - Destroyed" plants count under Harvested, because a destroyed plant was still harvested (sent plants count as Out). Only the plain "Destroyed" status from before 0.14 counts under Destroyed. The totals don't change, only which column a plant is in.

### 15. Current Plants (`tests/test_current_plants.php`)
*   **Drying counts:** the Current Plants report counts growing and drying plants, because drying plants are still on site until they're sent or destroyed. It used to count growing plants only, so a crop that had been cut and was drying disappeared from it.
*   **Agrees with the stocktake:** each genetics' count matches the annual stocktake's end balance, and every plant status the database allows is either on hand or departed, never both.
*   **Every genetics listed:** alphabetically, with 0 where there are none, so "Hide rows with all zero values" still works. The page gets its numbers from `currentPlantCounts()` and says drying plants are included.

### 16. NZ Time (`tests/test_nz_time.php`)
*   **Upgrading a 1.0.x install:** builds a database with times stored the old way (UTC, from SQLite's `DATETIME('now')`), runs `performMigrations()`, and checks each one now reads NZ time: summer and winter time, both sides of a daylight saving change, and entries that move month or year (a plant sent on the morning of 1 March leaves February's report and joins March's).
*   **Left alone:** flower deducted by a shipping manifest (always NZ time), dates without a time, blank dates and anything that isn't a date.
*   **Exactly once:** a second run changes nothing, fresh installs have nothing to convert, entries written after the upgrade are never shifted, and a conversion that has to be retried only touches the rows that existed before the upgrade.
*   **No UTC clock:** no page or handler uses SQLite's `'now'` or `CURRENT_TIMESTAMP`; handlers stamp entries with `ledgerTimestamp()`, and report dates are shown as stored instead of being re-read in the browser's time zone.

### 17. Agency Report Reminders (`tests/test_report_reminders.php`)
*   **Windows, not queues:** the monthly reminder only shows on days 1-7 (and only if last month shipped materials); the annual reminder only in January (and only with prior-year data). At most two banners, ever.
*   **Dismissals:** dismissing or drafting a period keeps it silent across reloads; fresh installs are never flooded.

### 18. Monthly Report Periods (`tests/test_report_periods.php`)
*   **Last month is the previous calendar month:** on the 29th, 30th and 31st, "Last month's materials out" used to show this month's figures under last month's heading, because `strtotime('-1 month')` on 31 July gives "31 June", which PHP rolls over to 1 July. Checked on month ends, across the new year and in a leap year.
*   **Right rows:** the report holds only sends and lab samples dated inside the month, including its first and last second.
*   **Heading and figures agree:** the page passes its month to the data endpoint, and anything other than a real `YYYY-MM` in the URL is ignored.

### 19. Company Adding (`tests/test_company_adding.php`)
*   **One way in:** Administration → Add Verified Company and the "+ Add new company…" pop-up (Harvest / Destroy / Send, Record dry weight, Generate Shipping Manifest) both save through `addVerifiedCompany()`.
*   **Already there:** a license number that's already on file is recognised as that company, and its details come back so the page can select it. Another company's contact email is refused, as when editing.
*   **Complete details:** every field is required, the email must be valid, and nothing is saved when something's missing.
*   **Still never deleted:** `company_lib.php` contains no delete. The manifest form makes you choose each company rather than defaulting to the first in the list.

### 20. Company Editing (`tests/test_company_editing.php`)
*   **Annual license renewal:** updating a verified company's license number, address, or contact persists correctly.
*   **Uniqueness:** a license number or contact email belonging to a *different* company is rejected; re-saving a company's own values always succeeds.
*   **Design rule:** asserts `company_lib.php` contains no delete operation. Verified companies can be edited but never deleted.

### 21. Own Company Details (`tests/test_own_company.php`)
*   **Stored as typed:** apostrophes, quotes, ampersands and line breaks in your company details are saved exactly as entered. 1.0.x ran them through `FILTER_SANITIZE_STRING`, so "Joe's Farm" reached Agency emails as "Joe&#39;s Farm".
*   **Clear refusals:** a missing name, license number or address, or an invalid email, is refused with a message saying which, and nothing is saved.
*   **One-off repair:** details saved by 1.0.x get their real characters back on upgrade, recorded in `DataMigrations` so it never runs again.
*   **Shown safely:** the report headings and the manifest form escape the details, and `escapeHtml()` escapes quotes.

### 22. License Alerts (`tests/test_license_alerts.php`)
*   **Shared windows:** the nav banner (3 days) and Dashboard list (30 days) use one helper; each returns the right licenses for its window.
*   **Acknowledgment:** acknowledged licenses disappear from both surfaces; other document categories and licenses without expiry dates are never alerted.

### 23. License Expiry Limit (`tests/test_license_expiry.php`)
*   **The limit:** a license upload may expire up to 15 months from today, because licenses are annual and a renewal can be issued up to 3 months early (it used to be 12 months, which blocked early renewals). Exactly on the limit is accepted, one day past it is refused, and month ends clamp (15 months from 30 November is 29 February).
*   **Bad input:** text, impossible dates and wrong formats are refused; already-expired licenses can still be uploaded for the record.
*   **One rule everywhere:** `upload.php` and the Company Licenses date picker both use the shared helper.

### 24. Download Filenames (`tests/test_download_names.php`)
*   **Original names:** uploaded documents download under the name they were uploaded as; generated manifests lose their `uniqid()` prefix.
*   **Header safety:** the `Content-Disposition` value is a single quoted filename with no trailing semicolon, and matches the parser Android's download manager (used by the Home Assistant app) relies on. A malformed header made phones save licenses as `download-2.php`.
*   **MIME types:** correct types for PDFs and images.

### 25. Maker Logo in the Menu (`tests/test_nav_brand.php`)
*   **Loads under ingress:** the Chill Division logo beside the GRACe name uses a relative, cache-busted path to a PNG that ships with the add-on, with alt text, and its width and height match the file so the menu doesn't jump as it loads.
*   **Both themes:** it's a black wordmark on a transparent background, and the dark theme turns it white.
*   **Room in the menu:** with the logo, the brand and all four menu items need about 890px on one line, so the menu folds into the hamburger below 960px (not 768px). Tablets in portrait, like iPads at 810-834px, get the folded menu instead of a squashed one.

### 26. Theme Colours (`tests/test_theme_overrides.php`)
*   **GRACe's colours win:** the light and dark colours in `growcart.css` sit on top of Pico's own themes, so every rule there that sets Pico's colours for a theme has to be at least as specific as Pico's theme selectors, and `growcart.css` has to load after Pico so a tie goes to GRACe. Pico's light theme uses `:root:not([data-theme=dark])`, which beat the old bare `[data-theme="light"]`, so up to 1.3.0 the light theme showed Pico's blue buttons and links, a white page and Pico's focus rings. The theme blocks now start with `:root`.
*   **Easy to read:** in both themes, text, muted text and links reach 4.5:1 on the page and on cards, as does the text on main buttons (normal and under the pointer) and on outline buttons. The edges of fields and tick boxes, and of the field you're in, reach 3:1, the brand guide's minimum for graphics. White on GRACe's brighter green (#16a34a) is only 3.3:1, which is why the main buttons use #15803d.
*   **Small coloured text (1.4.0):** badges, the menu item you're on, the version number, success and error messages and the licence banner use their own text colours (`--g-accent-text`, `--g-warning-text`, `--g-danger-text`, `--g-info-text`), at least 4.5:1 on their see-through tint over a card or the page, in both themes. Up to 1.3.x the light theme used the tints' own colours for the text, 2.8 to 4.4:1.
*   **Danger and warning from the brand guide (1.4.1):** the light theme uses the Chill Division brand guide's Danger #b42318, Danger soft #fdf3f2 with its #f0c9c4 border and Warning #b4541a, and the dark theme its colours for use on black, #f4978e and #d9773a. Danger buttons are #b42318 with white text in both themes, as in Visitors and PISTIL. Red text reaches 4.5:1 on cards and the page, and the red and orange edges 3:1. The guide has no tint for badges, so red and orange badges use its colours, faint, and orange badge text is the same orange, darker (#8f4315), because #b4541a is only 4.1:1 on its tint. The Tailwind reds and ambers GRACe used up to 1.4.0 mustn't come back.
*   **The counting:** a small specificity counter checks the selectors (attributes and pseudo-classes count as classes, `:not()` as its argument, `:where()` as nothing), with known answers so a mistake in it shows up.

### 27. Inter Font (`tests/test_fonts.php`)
*   **Ships with the add-on:** GRACe's text is Inter, the Chill Division font, served from `fonts/inter/` so it works under ingress and on a Home Assistant box with no internet. Every `url()` in `growcart.css` is a relative path to a file in the add-on, and no page, script or stylesheet loads anything from another site, such as Google Fonts.
*   **Its licence:** Inter is free under the SIL Open Font License 1.1, which has to travel with every copy of the fonts. `fonts/inter/OFL.txt` holds it, with the Inter Project Authors' copyright line.
*   **Real fonts, every letter:** both files are WOFF2 fonts (not a saved error page) covering every weight, and between them they cover plain Latin and the letters with macrons (ā, ē, ī, ō, ū and capitals). Inter comes first in the font list.
*   **The detectors:** the url() reader, the relative path check and the unicode-range reader have known answers, so a mistake in them shows up.

### 28. Tables on a Phone (`tests/test_phone_tables.php`)
*   **One value per line:** under 768px wide, a table marked `wide-table` keeps each value on one line and scrolls sideways, instead of squeezing every column down to its longest word (a date over three lines, a company's address down the screen a word at a time). Its headers can wrap. A `cell-long` cell (an address, a route, a reason) wraps at a readable width, and a row with one cell across the table ("Nothing to report") wraps as usual.
*   **Only on phones:** the rules sit under `@media (max-width: 767.98px)`, so tablets and PCs lay tables out as before.
*   **Which tables:** the monthly reports, the annual stocktake, both tables on Harvest / Destroy / Send, All plants, Verified companies, Complete manifest, the chain of custody shipment exchanges and Record dry weight change's recent entries, with their long cells marked. Tables that fit a phone, or nearly do, stay unmarked (the file lists, Receive plants' recent entries), so they don't start scrolling sideways.
*   **The detectors:** the @media block finder, the rule splitter and the declaration reader have known answers, so a mistake in them shows up.

### 29. Dashboard Links (`tests/test_dashboard_links.php`)
*   **Cards open their list:** "Plants growing" and "Plants drying" on the Dashboard open All plants already filtered to Growing or Harvested - Drying, the same statuses the cards count, so the number on the card matches the list.
*   **Only real filters:** the list page applies a status from the address only if it's one of its filter choices, and loads its script with the version tag so the change reaches browsers after an update.

### 30. Marking Manifest Plants as Sent (`tests/test_manifest_mark_sent.php`)
*   **Where the form goes:** a plant manifest from us to another company with "Then mark these plants as sent" on goes to Harvest / Destroy / Send; with it off, or for flower, plants coming in or between two other companies, it goes to the manifest as before.
*   **What gets filled in:** only a plant manifest from us fills in its genetics, count and company; flower, incoming, unknown and non-numeric ids fill in nothing.
*   **Nothing is saved early:** the plants are only ticked (drying plants first) and still have to be confirmed. Afterwards it returns to the manifest with `location.replace()`, so going Back can't reopen the ticked page.

### 31. Report Reminders on a Phone (`tests/test_report_notify.php`)
*   **When:** from 9am on the first weekday of the month (Monday when the 1st is a weekend), catching up within the Dashboard's first week if GRACe was off, and never twice in a month.
*   **What:** off until switched on with a device chosen; nothing in a month with nothing to report, or once the report is sent or dismissed on the Dashboard; January names the materials-out report and the annual stocktake together; a failed send is tried again on the next check.
*   **Settings:** only a device Home Assistant offers can be chosen, and reminders can't be switched on while Home Assistant can't be reached. Phones (the Home Assistant app) are listed first, without the catch-all services.
*   **Home Assistant:** starts a stand-in for the Supervisor and checks the real requests: the notify service path, the add-on's token, the title and message, an unknown device, a refused device name, and Home Assistant being down.
*   **Wiring:** `homeassistant_api: true` in `config.yaml`, the PHP command line in the image, the executable `report-reminders` service that runs the check every few minutes, the check refusing web requests, and the Administration card and menu.

### 32. Asset Versions (`tests/test_asset_versions.php`)
*   **Fresh after an update:** every local script and stylesheet a page loads carries the asset version (`?v=` and `GRACE_ASSET_VERSION`, which each release bumps), so browsers fetch the new copy instead of keeping an old one. Many page scripts used to load without it.
*   **Set before use:** every page that uses it loads `header.php`, which sets it, first; `footer.php` copies it into `$assetVersion`.

### 33. Retiring Genetics (`tests/test_retire_genetics.php`)
*   **Upgrading:** a 1.2 database gets the `retired_at` column in place, with every genetics in use and every plant and flower entry still linked to it. A second run changes nothing.
*   **Only with nothing on site:** plants growing or drying, or flower on hand, stop it, and the message says what's there ("2 plants growing, 1 drying and 1,234.5 g of flower"). History alone doesn't, and neither do shipments already sent while their manifest is In Progress. A flower balance within 0.05 g of zero (hundredths from an older version) counts as none, so 0.1 g entries can always clear it.
*   **Hidden from new entries:** Receive plants or take clones, Record dry weight change and Generate shipping manifest list only genetics in use, and receiving plants, recording flower and generating a manifest refuse a retired one, in case the form was opened before it was retired.
*   **Reports never change:** the annual stocktake, Current plants, the monthly report, recent entries and stock on hand are identical before and after retiring and bringing back. Only the genetics library, the database setup and the Retire genetics page know about `retired_at`.
*   **Bring back:** "Bring back" undoes it, and adding a retired genetics' name again (any capitals or spaces) brings it back instead of making a second one.

### 34. Static Code Analysis (`tests/static_checks.sh`)
*   **Critical Paths:**
    *   Verifies Database path is `/data/grace.db`
    *   Verifies Upload path is `/data/uploads/`
*   **Limits:** checks for `1024 * 1024` (1MB) logic in `image-compress.js`.
*   **Timezone:** Verifies `Pacific/Auckland` is set.
*   **Security:** Scans for dangerous relative path usage (`__DIR__ . '/uploads'`).
*   **Duplicates:** Scans for duplicate `<script src="...">` tags in PHP files (prevent redeclaration errors).
*   **PHP extensions:** Fails on `ctype_*` or `mb_*` functions. The add-on image only loads `pdo`, `pdo_sqlite` and `session` on top of PHP's core, so they would crash in production even though they work on a dev PC.
*   **Tests stay out of /data:** every `tests/test_*.php` that loads GRACe's own PHP has to `define('GRACE_TEST_MODE', true)` first. Without it, loading `init_db.php` opens `/data/grace.db` and runs its migrations, so four tests used to open the developer's own database on every run. Tests use their own database in the system's temp folder.

### 35. Version Consistency (`tests/test_version_consistency.php`)
*   **Why:** Ensures the version number is identical across:
    *   `config.yaml` (Home Assistant)
    *   `nav.php` (UI Display)
    *   `CHANGELOG.md` (Release Notes)
*   **Release helper** (`tests/test_bump_version.php`): `tests/bump_version.php x.y.z` refuses a bad or older version and changes nothing until the changelog has the new entry; then it sets the version everywhere, and running it again changes nothing.

### 36. PHP Syntax Check (`tests/syntax_check.sh`)
*   **Linting:** Runs `php -l` on all PHP files in `grace_addon/files/general/www/public/` to catch syntax errors before runtime.

### 37. Shipping Manifest PDF (`tests/test_manifest_pdf.php`)
*   **Macrons print:** a manifest for "Ōtaki Whānau Growers Ltd" at "12 Māori Road" has every piece of text drawn in Inter, embedded in the PDF, with the macrons in place. Up to 1.3.x it used TCPDF's Helvetica, which has no macrons, and printed "?taki Wh?nau Growers". TCPDF always lists Helvetica as a resource, so the test follows which font draws each piece of text, not which fonts are listed.
*   **The brand look:** the Chill Division logo is on it, dates are day/month/year, and a manifest with plain names still builds.
*   **The files:** `TCPDF/fonts` holds Inter regular and semibold (`inter.*`, `interb.*`, made by `tests/build_pdf_fonts.php`) with Inter's licence (`inter-OFL.txt`). The print logo is a PNG with no alpha channel, because TCPDF needs GD or Imagick for one with alpha and the add-on image has neither.
*   **TCPDF's cache:** TCPDF deletes images in its cache folder when it's done, and that defaulted to the whole temp folder, so a copy of GRACe under `/tmp` lost its logo. GRACe gives TCPDF a folder of its own, and the test checks the logo is still there afterwards.

### 38. Wording and Consistency (`tests/test_wording.php`)
*   **Same name everywhere:** each card on Tracking, Reporting and Administration opens a page with that name as its heading and in the browser tab (1.3.x had "Record dry weight change" open "Record Flower Transaction", and five more like it).
*   **The brand guide's writing rules:** headings, buttons, labels, table headers and cards are in sentence case (names like GRACe, Form D and SOPs keep their capitals), form labels have no colon at the end, a licence is spelt the NZ way, on-screen text has no semicolons or long dashes, and pages say they're in NZ English (`lang="en-NZ"`), so browsers spell-check the NZ way.
*   **Dates and numbers:** dates on screen are 26/11/2026 (the Dashboard, the licence banner and the document lists showed 2026-11-26 or 26-11-2026). Materials-out and stocktake totals have no stray ".00", the Dashboard says "1 plant", and number columns are marked, right-aligned and in tabular figures so they line up.
*   **Where things live:** the menu says Tracking, All plants sits under Reporting (and the menu highlights Reporting on it), and Receive plants or take clones asks for the genetics before the number, in a card as wide as the recent entries under it, like Record dry weight change.
*   **Home Assistant's own word:** Home Assistant renamed add-ons to apps in 2026.2, so on-screen text, the user guide, the grower half of the README and the repository's name say app (and Settings → Apps), apart from one sentence telling older versions what apps used to be called. The README's install steps start with the one-click link. "add-on" stays for the technical side growers never see, like the add-on image and the `grace_addon` slug.

### 39. The Add-on Image on Any PHP (`tests/test_image.php`)
*   **Why:** Home Assistant moves its base image to newer Alpine releases, and Alpine drops older PHP (Alpine 3.23 dropped 8.2). Up to 1.4.0 the image asked for PHP 8.3 by name, so once Alpine drops 8.3 every install's update would fail to build.
*   **Picking a PHP:** the Dockerfile tries `PHP_VERSIONS` (8.4, then 8.3, then 8.5), stops at the first one Alpine has, writes it to `/etc/grace-php`, and fails the build if Alpine has none. It installs the command line, PHP-FPM, `pdo`, `pdo_sqlite` and `session`, and loads only those three extensions.
*   **Nothing names a version:** the Dockerfile and everything under `files/general/etc` are free of names like `php83` or `/etc/php83`. PHP is `/usr/local/bin/php` and PHP-FPM is `/usr/local/sbin/php-fpm` (the Dockerfile makes that folder, the base image has none), started with `/etc/grace/php-fpm.conf`, which listens where nginx sends pages and answers its health check.
*   **The services:** nginx, PHP-FPM and the report reminders, each executable and started through `with-contenv`.
*   **In CI:** GitHub builds the image as Home Assistant does (no build arguments), on Alpine 3.21, for ARM, and with PHP 8.3 and 8.5 picked on purpose. Each image checks its PHP-FPM and nginx settings, runs this suite inside itself with every PHP warning and deprecation shown (any one fails the run), and is started the way Home Assistant starts it by `tests/container_smoke.sh`, which loads every page with demo data and fails on anything in the log.

## Demo / Development Helpers (not part of CI)

*   `tests/seed_demo_data.php [--force] [--legacy]` fills a dev database with realistic content (plants, ledger entries, companies, documents, manifests, and a retired genetics). `--legacy` shapes it like a 1.0.x install (old Genetics columns, UTC times) so you can watch the 1.1 upgrade run on the next page load. See DEVELOPMENT.md.
*   `tests/demo_report_reminders.php [from] [to]` replays the dashboard reminder decisions for any date range against the dev database.
*   `tests/ha_standin.php` stands in for Home Assistant's API so Administration → Report reminders can be tried on a dev machine. See "Trying report reminders" in DEVELOPMENT.md.
*   `tests/capture_screenshots.ps1 [-Only name,name] [-Database path]` (Windows, headless Edge) retakes the screenshots in `docs/screenshots/` from the dev server, including the "What's new" pop-up. `-Database` is the dev server's database in WSL, `/data/grace.db` unless you say otherwise. See "Refresh the screenshots" in DEVELOPMENT.md.
*   `tests/build_pdf_fonts.php inter.ttf interb.ttf` turns Inter into the font files TCPDF uses for the manifest PDF. See "The manifest PDF's fonts" in DEVELOPMENT.md.
*   `tests/bump_version.php x.y.z` sets the version in `config.yaml`, `nav.php` and `GRACE_ASSET_VERSION` once the changelog entry is written. See the release checklist in DEVELOPMENT.md.

## Manual Verification Checklist

The CI suite is PHP-only, so browser behaviours still need a manual pass
(spin up a dev server per DEVELOPMENT.md and use the seeded demo data):

*   [ ] **1MB Upload Limit**: Try uploading a >1MB file (after disabling JS compression) to verify server-side rejection.
*   [ ] **Image Compression**: Upload a large image and inspect the server for the compressed version.
*   [ ] **Persistent Data**: Verify `/data` contains `grace.db` and `uploads/` after a restart (in Home Assistant).
*   [ ] **Quick select** (Harvest / Destroy / Send): selecting N of a genetics ticks the oldest/youngest N including drying plants, re-running replaces that genetics' selection, and manual ticks still work.
*   [ ] **Confirm steps** (Receive plants, Record dry weight): pressing the button shows a summary; Cancel saves nothing and keeps the form filled in; Confirm saves and shows what was recorded.
*   [ ] **Large entries**: set Administration → Entry warning limits low (say 3 plants and 10 g), then receive 5 plants, record 20 g and generate a 12-plant manifest. Each confirm shows the red warning and Confirm stays disabled until the tick box is ticked. Put the limits back afterwards.
*   [ ] **What's new**: seed with `--legacy` (an upgraded install) and open any page. The pop-up shows the newest changelog section folded, "Show more…" opens it into a scrolling area, and after "Got it" it doesn't come back in any browser. A normal seed (a new install) never shows it. Administration → What's new shows the notes any time. Check it at phone size too. To check catching up, set `whatsNewSeenVersion` in the `Settings` table to an older version (say `1.2.0`) before opening a page: each newer version's notes show under their own label, newest first.
*   [ ] **Dashboard banners**: report reminder banners appear in their windows (use `dashboard.php?demo_date=YYYY-MM-DD`), Dismiss persists, and acknowledged licences stay out of "Licence renewals due".
*   [ ] **Draft email buttons**: open a pre-filled email in a new tab (webmail-safe) on the monthly and annual report pages.
*   [ ] **Licence date picker**: on Company licences, the date picker stops at 15 months from today.
*   [ ] **Dashboard cards**: "Plants growing" and "Plants drying" open All plants with the filter already set, showing as many plants as the card says.
*   [ ] **Manifest plants**: generate a plant manifest to an external company with "Then mark these plants as sent" on. Harvest / Destroy / Send opens with that many plants ticked (drying first), Send external and the company chosen; confirming marks them sent and returns to the manifest. With the toggle off it goes straight to the manifest.
*   [ ] **Report reminders** (on a real Home Assistant): Administration → Report reminders lists the phones with the Home Assistant app, "Send a test notification" arrives on the chosen one, and after switching on and saving the page shows when the next reminder can go out.
*   [ ] **Theme colours and buttons**: in the light theme, buttons and links are GRACe green on the soft green-grey page (not Pico's blue on white), and pressing Tab through a form puts a solid green ring on each box. In both themes buttons are pill shaped, second actions (Cancel, Dismiss, Choose File, Retire) are outlines that turn green under the pointer, and fields and tick boxes have a clear edge. Check a phone, a tablet (about 820px) and a PC.
*   [ ] **Inter font**: text on every page is Inter, the Chill Division font, even on a Home Assistant box with no internet. A name with macrons (Ōtaki, Māori) shows in the same font as the letters around it.
*   [ ] **Tables on a phone**: at phone width (390px), Last month's report keeps each entry on one line, with the company and its address on two lines when you swipe across. Dates on Chain of custody documents and licence numbers on Verified companies stay on one line too. Tables that fitted the screen before, like Receive plants' recent entries, still do.
*   [ ] **Maker logo**: the Chill Division logo shows beside GRACe on the light and dark themes. At tablet width (about 820px) the menu folds into the hamburger with nothing squashed, and above 960px all four menu items sit on one line.
*   [ ] **Retire genetics**: Administration → Retire genetics greys out Retire for genetics with plants or flower on site and says what's there. Retiring one with nothing on site asks first; afterwards it's missing from Receive plants or take clones, Record dry weight change and Generate shipping manifest, but still in every report. "Bring back" returns it, and so does typing its name in "+ Add new genetics…" (it's selected for you).
*   [ ] **Manifest PDF**: generate a manifest to a company with macrons in its name or address (add one called "Ōtaki Whānau Growers" at "12 Māori Road"). The PDF has the Chill Division logo top left, its text is Inter, and the macrons print. Plain names print as before.
*   [ ] **Entry pages**: on a PC, Receive plants or take clones puts Genetics, How many plants and Add plants side by side, and Record dry weight change its four fields, each in a card as wide as the recent entries below. On a phone they stack. Choosing "Testing" or "Other" on Record dry weight change still shows the company or the reason box.
*   [ ] **Numbers and dates**: Last month's materials out shows totals like 5628 (not 5628.00) and the card above them like 5,628 g. Number columns line up on the right in the reports, Current plants, All plants and recent entries. Every date on screen reads like 26/11/2026, and the Dashboard says "1 plant" for one.
