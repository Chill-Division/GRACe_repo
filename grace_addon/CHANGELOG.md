## [1.4.2] - 2026-12-01

### Minor bug fixes and reliability improvements
- Updated warning and error colours to match the Chill Division brand guide across both dark and light themes, and made the large-entry warning easier to read.
- Fixed licences that are expired or due for renewal not always showing in red on the Dashboard and Company licences.

## [1.4.1] - 2026-11-30

### Minor bug fixes and reliability improvements
- Updated GRACe to run on newer versions of PHP, so it keeps installing and updating smoothly as Home Assistant moves to newer system software.

## [1.4.0] - 2026-11-26
A tidy-up across GRACe: clearer names, easier forms, and manifests that print macrons properly.

### Changes
- "Plant Tracking" is now "Tracking", and "List all plants" is now "All plants", under Reporting.
- Receive plants and Record dry weight change lay their fields out side by side on a PC, above your recent entries.
- If you skipped an update, What's new now shows its notes too.

### Minor bug fixes and reliability improvements
- Fixed UI inconsistencies and ensured accurate reproduction across both dark and light-theme viewing, for desktop, tablet and mobile.
- Embedded fonts to ensure accurate reproduction of macrons and te reo Māori characters across all device types.
- Shipping manifests print names with macrons properly, in the Chill Division look.
- Totals no longer end in .00, dates read 26/11/2026 everywhere, and the Dashboard says "1 plant".

## [1.3.0] - 2026-10-11

### What's new
- **Retire genetics you no longer use.** Added one with a typo, or stopped growing it? Administration → Retire genetics takes it off the lists for adding plants, recording flower and making a manifest. You can retire it once none of it is left on site, and your reports and history don't change. Changed your mind? Press "Bring back", or add its name again.

## [1.2.0] - 2026-10-11
Report reminders on your phone, plants marked as sent straight from a manifest, and a fix to the annual stocktake.

### What's new
- **Report reminders on your phone.** Administration → Report reminders: switch them on, choose your phone (it needs the Home Assistant app) and send a test. From 9am on the first weekday of each month, if a report is due, GRACe sends you one notification.
- **Mark plants as sent straight from a manifest.** On a manifest for plants going to another company, leave "Then mark these plants as sent" on. Harvest / Destroy / Send opens with those plants ticked and the company chosen, so you check them, confirm, and you're back at the manifest.

### Important fixes
- **Harvested plants count as harvested on the annual stocktake.** Plants marked Harvested - Destroyed used to be counted under Destroyed, which left the Harvested column at 0. They count as Harvested now. The totals and closing stock don't change, but if you open an older year's stocktake again, those plants move columns.

### Changes
- "Plants growing" and "Plants drying" on the Dashboard open a list of just those plants.
- Quick select on Harvest / Destroy / Send can now start with the drying plants.
- GRACe can now send notifications through Home Assistant. It only does if you switch report reminders on.
