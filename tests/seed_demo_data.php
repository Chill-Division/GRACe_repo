<?php
/**
 * seed_demo_data.php, populate a local dev database with realistic demo data.
 *
 * Usage (from the repo root):
 *   php tests/seed_demo_data.php           # seeds an empty database
 *   php tests/seed_demo_data.php --force   # wipes /data/grace.db first, then seeds
 *   php tests/seed_demo_data.php --force --legacy
 *       seeds a database shaped like GRACe 1.0.x, so you can watch the 1.1
 *       upgrade happen on the next page load: the old Breeder and Genetic
 *       Lineage columns (filled in on some genetics) are removed, with the
 *       filled-in values kept in LegacyGeneticsDetails, and plant and flower
 *       times, stored in UTC like 1.0.x did, are converted to NZ time
 *
 * Requires the persistent dirs used by the app: /data and /data/uploads
 * (see DEVELOPMENT.md). Never run this against a real production database:
 * it refuses to touch a DB that already has company info unless --force is given.
 */

$publicDir = __DIR__ . '/../grace_addon/files/general/www/public';
$dbPath = '/data/grace.db';
$uploadDir = '/data/uploads/';

$force = in_array('--force', $argv ?? [], true);
$legacy = in_array('--legacy', $argv ?? [], true);

if (!is_dir('/data') || !is_writable('/data')) {
    fwrite(STDERR, "ERROR: /data does not exist or is not writable.\n");
    fwrite(STDERR, "Create it first:  sudo mkdir -p /data/uploads && sudo chown -R $(whoami) /data\n");
    exit(1);
}

if ($force && file_exists($dbPath)) {
    unlink($dbPath);
    echo "Removed existing $dbPath\n";
}

require_once $publicDir . '/init_db.php';
$pdo = initializeDatabase();

// Safety check: don't seed on top of real data
$count = (int) $pdo->query("SELECT COUNT(*) FROM OwnCompany")->fetchColumn();
if ($count > 0) {
    fwrite(STDERR, "ERROR: database already has company data. Re-run with --force to wipe and reseed.\n");
    exit(1);
}

/** Build a minimal but valid one-page PDF so seeded documents actually open. */
function buildDemoPdf($title)
{
    $text = '(GRACe demo document: ' . str_replace(['\\', '(', ')'], '', $title) . ')';
    $objects = [
        "<</Type /Catalog /Pages 2 0 R>>",
        "<</Type /Pages /Kids [3 0 R] /Count 1>>",
        "<</Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources <</Font <</F1 5 0 R>>>>>>",
        null, // content stream, built below
        "<</Type /Font /Subtype /Type1 /BaseFont /Helvetica>>",
    ];
    $stream = "BT /F1 16 Tf 72 720 Td $text Tj ET";
    $objects[3] = "<</Length " . strlen($stream) . ">>\nstream\n$stream\nendstream";

    $pdf = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objects as $i => $body) {
        $offsets[$i + 1] = strlen($pdf);
        $pdf .= ($i + 1) . " 0 obj\n$body\nendobj\n";
    }
    $xrefPos = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
    foreach ($offsets as $off) {
        $pdf .= sprintf("%010d 00000 n \n", $off);
    }
    $pdf .= "trailer\n<</Size " . (count($objects) + 1) . " /Root 1 0 R>>\nstartxref\n$xrefPos\n%%EOF";
    return $pdf;
}

/**
 * A seed time relative to now, e.g. seedTime('-3 days'), as 'Y-m-d H:i:s'.
 * Pass several modifiers as an array; they're applied in order (PHP ignores
 * '+14 days' when it shares a string with 'first day of last month').
 * GRACe stores NZ time. $asOldUtc gives the UTC time instead, the way 1.0.x
 * stamped plants and manual flower entries (used by --legacy).
 */
function seedTime($modifiers, $asOldUtc = false)
{
    $time = new DateTimeImmutable('now', new DateTimeZone('Pacific/Auckland'));
    foreach ((array) $modifiers as $modifier) {
        $time = $time->modify($modifier);
    }
    if ($asOldUtc) {
        $time = $time->setTimezone(new DateTimeZone('UTC'));
    }
    return $time->format('Y-m-d H:i:s');
}

/** Insert a document row + matching file on disk so download links work. Returns the document id. */
function seedDocument($pdo, $uploadDir, $category, $originalName, $daysAgoUploaded, $expiryDate = null, $acknowledged = 0)
{
    $uniqueName = uniqid('demo_', true) . '.pdf';
    $dir = $uploadDir . $category;
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    file_put_contents($dir . '/' . $uniqueName, buildDemoPdf($originalName));

    $stmt = $pdo->prepare("INSERT INTO Documents (category, original_filename, unique_filename, upload_date, expiry_date, acknowledged)
                           VALUES (?, ?, ?, ?, ?, ?)");
    $stmt->execute([$category, $originalName, $uniqueName, seedTime("-$daysAgoUploaded days"), $expiryDate, $acknowledged]);
    return (int) $pdo->lastInsertId();
}

/** Write a demo manifest PDF into uploads/manifests and return its unique filename. */
function seedManifestPdf($uploadDir, $manifestLabel)
{
    $dir = $uploadDir . 'manifests';
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    $uniqueName = uniqid('demo_', true) . '-shipping-manifest.pdf';
    file_put_contents($dir . '/' . $uniqueName, buildDemoPdf($manifestLabel));
    return $uniqueName;
}

$pdo->beginTransaction();

// --- Own company -----------------------------------------------------------
$pdo->exec("INSERT INTO OwnCompany (company_name, company_license_number, company_address, primary_contact_email)
            VALUES ('Demo Cultivation Co', 'MCA-2026-0042', '123 Greenhouse Road, Nelson 7010', 'grower@demo.example')");

// --- External companies ----------------------------------------------------
$pdo->exec("INSERT INTO Companies (name, license_number, address, primary_contact_name, primary_contact_email, primary_contact_phone) VALUES
            ('Kiwi Cannabis Labs', 'MCA-LAB-117', '8 Science Drive, Wellington 6011', 'Tessa Trichome', 'lab@demo.example', '04 555 0117'),
            ('Aotearoa Offtake Partners', 'MCA-2026-0099', '45 Harbour View, Auckland 1010', 'Bud Buyer', 'buyer@demo.example', '09 555 0099'),
            ('South Island Genetics', 'MCA-2026-0007', '2 Alpine Way, Christchurch 8011', 'Clive Clone', 'genetics@demo.example', '03 555 0007')");

// --- Genetics ----------------------------------------------------------------
// Cultvar B is a typo nobody used (so it can be retired) and Cultivar F is
// retired, to show both on the Retire genetics page
$pdo->exec("INSERT INTO Genetics (name) VALUES
            ('Cultivar A'), ('Cultivar B'), ('Cultivar C'), ('Cultivar D'), ('Cultivar E'), ('Cultvar B'), ('Cultivar F')");

if ($legacy) {
    // Recreate the pre-1.1 shape: Breeder and Genetic Lineage columns, filled
    // in on SOME genetics and blank on others, like a real 1.0.x install
    // (which couldn't retire genetics either)
    $pdo->exec("ALTER TABLE Genetics DROP COLUMN retired_at");
    $pdo->exec("ALTER TABLE Genetics ADD COLUMN breeder TEXT");
    $pdo->exec("ALTER TABLE Genetics ADD COLUMN genetic_lineage TEXT");
    $pdo->exec("UPDATE Genetics SET breeder = 'Example Seeds', genetic_lineage = 'Cultivar X x Cultivar Y' WHERE name = 'Cultivar A'");
    $pdo->exec("UPDATE Genetics SET breeder = 'Demo Seed Co' WHERE name = 'Cultivar B'");
    $pdo->exec("UPDATE Genetics SET genetic_lineage = 'Cultivar X x Cultivar Y x Cultivar Z' WHERE name = 'Cultivar C'");
    $pdo->exec("UPDATE Genetics SET breeder = '', genetic_lineage = '' WHERE name = 'Cultivar D'");
} else {
    $pdo->prepare("UPDATE Genetics SET retired_at = ? WHERE name = 'Cultivar F'")->execute([seedTime('-20 days')]);
}

// --- Plants in a spread of statuses and ages -------------------------------
$plantRows = [
    // [genetics_id, status, created_days_ago, harvested_days_ago|null, company_id|null]
    [1, 'Growing', 95, null, null],   // mother
    [1, 'Growing', 34, null, null],
    [1, 'Growing', 34, null, null],
    [1, 'Growing', 34, null, null],
    [2, 'Growing', 21, null, null],
    [2, 'Growing', 21, null, null],
    [3, 'Growing', 60, null, null],
    [4, 'Growing', 12, null, null],
    [4, 'Growing', 12, null, null],
    [5, 'Growing', 7, null, null],
    [1, 'Harvested - Drying', 110, 6, null],
    [2, 'Harvested - Drying', 105, 4, null],
    [3, 'Harvested - Drying', 102, 2, null],
    [1, 'Harvested - Destroyed', 140, 45, null],
    [5, 'Destroyed', 30, 9, null],
    [3, 'Sent', 120, 8, 3],           // sent this month (if today >= 8th; harmless either way)
    [4, 'Sent', 130, 40, 2],          // sent last month
];
$stmt = $pdo->prepare("INSERT INTO Plants (genetics_id, status, date_created, date_harvested, company_id)
                       VALUES (?, ?, ?, ?, ?)");
foreach ($plantRows as $p) {
    $created = seedTime("-{$p[2]} days", $legacy);
    if ($p[3] !== null) {
        $harvested = seedTime("-{$p[3]} days", $legacy);
    } else {
        // 1.0.x filled a growing plant's harvest date with its creation time
        // (a column default); 1.1 leaves it blank until the plant leaves
        $harvested = $legacy ? $created : null;
    }
    $stmt->execute([$p[0], $p[1], $created, $harvested, $p[4]]);
}

// --- Flower (dried inventory ledger) ----------------------------------------
$flowerRows = [
    // [genetics_id, weight, type, reason, days_ago, company_id|null]
    [1, 612.50, 'Add', 'Harvest', 40, null],
    [2, 480.00, 'Add', 'Harvest', 35, null],
    [3, 295.5, 'Add', 'Harvest', 18, null],
    [1, -25.00, 'Subtract', 'Testing', 33, 1],     // last month-ish
    [1, -150.00, 'Subtract', 'Send external', 31, 2],
    [2, -10.00, 'Subtract', 'Testing', 5, 1],      // this month
    [3, -15.50, 'Subtract', 'Destroy', 2, null],
];
$stmt = $pdo->prepare("INSERT INTO Flower (genetics_id, weight, transaction_type, reason, transaction_date, company_id)
                       VALUES (?, ?, ?, ?, ?, ?)");
foreach ($flowerRows as $f) {
    $stmt->execute([$f[0], $f[1], $f[2], $f[3], seedTime("-{$f[4]} days", $legacy), $f[5]]);
}

// Outbound flower mid-last-month, whatever month it is right now, so the
// dashboard's monthly Agency report reminder always has something to show
// during the first 7 days of the month (see DEVELOPMENT.md for demo tips)
$stmt->execute([1, -42.00, 'Subtract', 'Send external', seedTime(['first day of last month', '+14 days', '10:00'], $legacy), 2]);

// --- Documents (with real files so downloads work) --------------------------
seedDocument($pdo, $uploadDir, 'licenses', 'cultivation-licence-2026.pdf', 320, date('Y-m-d', strtotime('+10 days')));  // triggers the expiry banner
seedDocument($pdo, $uploadDir, 'licenses', 'supply-licence-2026.pdf', 200, date('Y-m-d', strtotime('+9 months')));
// Expired but already acknowledged: must NOT appear in the nav banner or the
// dashboard's License Renewals Due list (regression check for 0.18.0)
seedDocument($pdo, $uploadDir, 'licenses', 'cultivation-licence-2025.pdf', 500, date('Y-m-d', strtotime('-80 days')), 1);
seedDocument($pdo, $uploadDir, 'sops', 'SOP-pest-management.pdf', 90);
seedDocument($pdo, $uploadDir, 'sops', 'SOP-harvest-procedure.pdf', 60);
seedDocument($pdo, $uploadDir, 'offtakes', 'offtake-agreement-aotearoa.pdf', 150);
seedDocument($pdo, $uploadDir, 'other_records', 'police-vet-check-grower.pdf', 45);
$cocDocId = seedDocument($pdo, $uploadDir, 'coc', 'coc-shipment-2026-05.pdf', 12);

// --- Shipping manifests (one completed, one awaiting its CoC) ----------------
// Manifests, and the flower they deduct, have always been stamped in NZ time
$manifestFlowerStmt = $pdo->prepare("INSERT INTO Flower (genetics_id, weight, transaction_type, reason, transaction_date, company_id)
                                     VALUES (?, ?, 'Subtract', 'Send external', ?, 2)");
$manifestStmt = $pdo->prepare("INSERT INTO ShippingManifests
    (sending_company_id, recipient_id, shipment_date, product_type, status,
     sending_company_name, receiving_company_name, genetics_id, genetics_name,
     quantity, destination_address, flower_transaction_id, coc_document_id, date_completed, manifest_file)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

// Completed: 200g of Cultivar B sent 3 days ago, CoC attached yesterday
$manifestFlowerStmt->execute([2, -200.00, seedTime('-3 days')]);
$sentFlowerId = (int) $pdo->lastInsertId();
$manifestStmt->execute([
    null, 2, seedTime('-3 days'), 'flower', 'Completed',
    'Demo Cultivation Co', 'Aotearoa Offtake Partners', 2, 'Cultivar B',
    200.00, '45 Harbour View, Auckland 1010', $sentFlowerId, $cocDocId, seedTime('-1 day'),
    seedManifestPdf($uploadDir, 'shipping-manifest-cultivar-b-200g.pdf'),
]);

// In Progress: a fresh Cultivar C shipment, flower already deducted, CoC still pending
$manifestFlowerStmt->execute([3, -50.00, seedTime('-1 day')]);
$pendingFlowerId = (int) $pdo->lastInsertId();
$manifestStmt->execute([
    null, 2, seedTime('-1 day'), 'flower', 'In Progress',
    'Demo Cultivation Co', 'Aotearoa Offtake Partners', 3, 'Cultivar C',
    50.00, '45 Harbour View, Auckland 1010', $pendingFlowerId, null, null,
    seedManifestPdf($uploadDir, 'shipping-manifest-cultivar-c-50g.pdf'),
]);

if ($legacy) {
    // 1.0.x had no record of the NZ time conversion, so the next page load
    // converts the UTC times seeded above, exactly like a real upgrade
    $pdo->exec("DROP TABLE IF EXISTS DataMigrations");
    // 1.0.x had no "What's new" either, so the first page load shows the
    // latest notes, exactly like a real upgrade
    $pdo->exec("DELETE FROM Settings WHERE name = 'whatsNewSeenVersion'");
}

$pdo->commit();

echo "Demo data seeded into $dbPath\n";
echo "  - 1 own company, 3 external companies, 7 genetics" . ($legacy ? '' : ' (1 retired)') . "\n";
echo "  - " . count($plantRows) . " plants (growing / drying / destroyed / sent)\n";
echo "  - " . (int) $pdo->query("SELECT COUNT(*) FROM Flower")->fetchColumn() . " flower ledger entries\n";
echo "  - 8 documents with downloadable demo PDFs in {$uploadDir}\n";
echo "  - 2 shipping manifests (1 completed with CoC attached, 1 awaiting completion)\n";
echo "  - 1 license expiring in ~10 days (exercises the expiry banner + dashboard warning)\n";
echo "  - 1 expired-but-acknowledged license (must stay hidden from dashboard alerts)\n";
if ($legacy) {
    echo "\nLegacy mode: Genetics still has the old Breeder and Genetic Lineage columns,\n";
    echo "filled in on 3 of the 7 genetics, and plant and flower times are in UTC like\n";
    echo "1.0.x stored them. Load any page and GRACe upgrades the database: the columns\n";
    echo "are removed (those 3 entries are kept in LegacyGeneticsDetails), the 1.3\n";
    echo "column for retiring genetics is added, and the times are converted to NZ time.\n";
}
