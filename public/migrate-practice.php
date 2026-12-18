<?php
/**
 * migrate-practice.php — schema for running the practice through the app and
 * its Claude connector: client profile fields, service terms, the sales tax
 * return tracker, documents, hearings, voided register numbers, recurring and
 * linked tasks, and the activity log.
 *
 * Safe to re-run: tables are CREATE IF NOT EXISTS and every column is checked
 * before it is added. Nothing is dropped or rewritten.
 *
 * Run once after deploying: /migrate-practice.php?secret=<deploy secret>
 */
set_time_limit(300);
header('Content-Type: text/plain; charset=utf-8');

$env = [];
$envPath = __DIR__ . '/../.env';
if (is_readable($envPath)) {
    foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if ($line[0] === '#' || !str_contains($line, '=')) continue;
        [$k, $v] = explode('=', $line, 2);
        $env[trim($k)] = trim(trim($v), "\"'");
    }
}

// Same secret as deploy.php, so it cannot be run by anyone who finds the URL.
$secret = $env['DEPLOY_SECRET'] ?? 'fti2026deploy';
if (PHP_SAPI !== 'cli' && !hash_equals($secret, (string) ($_GET['secret'] ?? ''))) {
    http_response_code(403);
    exit("Forbidden\n");
}

$pdo = new PDO(
    'mysql:host=' . ($env['DB_HOST'] ?? 'localhost') . ';dbname=' . ($env['DB_DATABASE'] ?? '') . ';charset=utf8mb4',
    $env['DB_USERNAME'] ?? '',
    $env['DB_PASSWORD'] ?? ''
);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function hasColumn(PDO $pdo, string $table, string $column): bool
{
    $q = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
    $q->execute([$table, $column]);
    return (bool) $q->fetchColumn();
}

function addColumns(PDO $pdo, string $table, array $columns): void
{
    foreach ($columns as $name => $definition) {
        if (hasColumn($pdo, $table, $name)) {
            echo "  {$table}.{$name} already there\n";
            continue;
        }
        $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$name}` {$definition}");
        echo "  added {$table}.{$name}\n";
    }
}

echo "== Columns\n";

addColumns($pdo, 'clients', [
    'ntn'            => 'VARCHAR(20) NULL',
    'strn'           => 'VARCHAR(20) NULL',
    'cnic'           => "VARCHAR(30) NULL COMMENT 'CNIC or registration number'",
    'address'        => 'TEXT NULL',
    'city'           => 'VARCHAR(100) NULL',
    'rto'            => "VARCHAR(150) NULL COMMENT 'RTO / jurisdiction'",
    'contact_person' => 'VARCHAR(150) NULL',
    'whatsapp'       => 'VARCHAR(30) NULL',
    'fee'            => 'DECIMAL(12,2) NULL',
    'client_since'   => 'DATE NULL',
    'assigned_to'    => 'BIGINT UNSIGNED NULL',
    'is_active'      => 'TINYINT(1) NOT NULL DEFAULT 1',
    'archived_at'    => 'TIMESTAMP NULL',
    'merged_into'    => 'BIGINT UNSIGNED NULL',
]);

addColumns($pdo, 'services', [
    'is_active'         => 'TINYINT(1) NOT NULL DEFAULT 1',
    'default_frequency' => 'VARCHAR(20) NULL',
]);

addColumns($pdo, 'client_services', [
    'start_date' => 'DATE NULL',
    'frequency'  => "VARCHAR(20) NULL COMMENT 'monthly, quarterly, annual, one_off'",
    'fee'        => 'DECIMAL(12,2) NULL',
    'status'     => "VARCHAR(20) NOT NULL DEFAULT 'active' COMMENT 'active, paused, ended'",
    'ended_on'   => 'DATE NULL',
    'notes'      => 'TEXT NULL',
]);

addColumns($pdo, 'tasks', [
    'recurrence'       => "VARCHAR(20) NULL COMMENT 'monthly, quarterly, annual'",
    'recurrence_until' => 'DATE NULL',
    'recurred_from'    => 'BIGINT UNSIGNED NULL',
    'link_type'        => "VARCHAR(30) NULL COMMENT 'client_service, st_return, it_return, fbr_notice, proceeding, process'",
    'link_id'          => 'BIGINT UNSIGNED NULL',
]);

addColumns($pdo, 'it_return_trackers', [
    'tax_year'    => 'SMALLINT UNSIGNED NULL',
    'filing_date' => 'DATE NULL',
    'ack_no'      => 'VARCHAR(60) NULL',
    'tax_payable' => 'DECIMAL(14,2) NULL',
    'refund'      => 'DECIMAL(14,2) NULL',
    'fee_billed'  => 'DECIMAL(12,2) NULL',
]);

addColumns($pdo, 'fbr_notices', [
    'source'          => "VARCHAR(20) NOT NULL DEFAULT 'email'",
    'compliance_date' => 'DATE NULL',
    'officer'         => 'VARCHAR(150) NULL',
    'rto'             => 'VARCHAR(150) NULL',
    'replied_on'      => 'DATE NULL',
    'reply_note'      => 'TEXT NULL',
]);

addColumns($pdo, 'proceedings', [
    'fbr_notice_id' => 'BIGINT UNSIGNED NULL',
]);

foreach (['file_numbers', 'letter_numbers'] as $t) {
    addColumns($pdo, $t, [
        'voided_at'   => 'TIMESTAMP NULL',
        'void_reason' => 'VARCHAR(500) NULL',
    ]);
}

// client_files becomes the document index: the file itself lives in the
// client's SharePoint folder when there is one, otherwise on the server.
addColumns($pdo, 'client_files', [
    'storage'   => "VARCHAR(20) NOT NULL DEFAULT 'local'",
    'item_id'   => 'VARCHAR(120) NULL',
    'web_url'   => 'VARCHAR(1000) NULL',
    'tax_year'  => 'VARCHAR(10) NULL',
    'period'    => "VARCHAR(7) NULL COMMENT 'YYYY-MM'",
    'link_type' => 'VARCHAR(30) NULL',
    'link_id'   => 'BIGINT UNSIGNED NULL',
    'via'       => "VARCHAR(20) NOT NULL DEFAULT 'app'",
]);

echo "\n== Tables\n";

$tables = [
"CREATE TABLE IF NOT EXISTS `st_return_trackers` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `client_id` BIGINT UNSIGNED NOT NULL,
  `period` DATE NOT NULL COMMENT 'first day of the tax period month',
  `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
  `due_date` DATE NULL,
  `filing_date` DATE NULL,
  `tax_payable` DECIMAL(14,2) NULL,
  `psid_no` VARCHAR(50) NULL,
  `cpr_no` VARCHAR(50) NULL,
  `assigned_to` BIGINT UNSIGNED NULL,
  `remarks` TEXT NULL,
  `updated_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  UNIQUE KEY `uniq_st_client_period` (`client_id`, `period`),
  INDEX `idx_st_period_status` (`period`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

"CREATE TABLE IF NOT EXISTS `proceeding_hearings` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `proceeding_id` BIGINT UNSIGNED NOT NULL,
  `hearing_date` DATE NOT NULL,
  `outcome` VARCHAR(30) NOT NULL COMMENT 'adjourned, heard, reserved, decided, not_held',
  `next_date` DATE NULL,
  `notes` TEXT NULL,
  `created_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  INDEX `idx_hearing_proceeding` (`proceeding_id`, `hearing_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

"CREATE TABLE IF NOT EXISTS `activity_logs` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id` BIGINT UNSIGNED NULL,
  `via` VARCHAR(20) NOT NULL DEFAULT 'app' COMMENT 'app, claude, system',
  `action` VARCHAR(20) NOT NULL,
  `subject_type` VARCHAR(60) NOT NULL,
  `subject_id` BIGINT UNSIGNED NULL,
  `client_id` BIGINT UNSIGNED NULL,
  `summary` VARCHAR(500) NULL,
  `changes` JSON NULL,
  `created_at` TIMESTAMP NULL,
  INDEX `idx_activity_client` (`client_id`, `created_at`),
  INDEX `idx_activity_subject` (`subject_type`, `subject_id`),
  INDEX `idx_activity_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
];

foreach ($tables as $sql) {
    preg_match('/`([a-z_]+)`/', $sql, $m);
    $pdo->exec($sql);
    echo "  {$m[1]} ready\n";
}

// Existing client-service links were all live, so they stay active.
$pdo->exec("UPDATE client_services SET status = 'active' WHERE status IS NULL OR status = ''");

// A client's IRIS login ID is their registration number: 13 digits is a CNIC,
// 7-8 digits (1234567 or 1234567-8) an NTN. Copy it into the new profile
// fields where those are still blank, so searches by NTN/CNIC work without
// anyone reading the credentials. Only the ID is copied, never a password.
echo "\n== NTN / CNIC from IRIS login IDs\n";
$rows = $pdo->query("SELECT id, fbr_username FROM clients WHERE fbr_username IS NOT NULL AND fbr_username <> '' AND (ntn IS NULL OR ntn = '') AND (cnic IS NULL OR cnic = '')")->fetchAll(PDO::FETCH_ASSOC);
$setNtn = $pdo->prepare('UPDATE clients SET ntn = ? WHERE id = ?');
$setCnic = $pdo->prepare('UPDATE clients SET cnic = ? WHERE id = ?');
$counts = ['ntn' => 0, 'cnic' => 0, 'skipped' => 0];
foreach ($rows as $r) {
    $digits = preg_replace('/\D/', '', $r['fbr_username']);
    if (strlen($digits) === 13) {
        $setCnic->execute([$digits, $r['id']]);
        $counts['cnic']++;
    } elseif (strlen($digits) === 7 || strlen($digits) === 8) {
        $setNtn->execute([substr($digits, 0, 7), $r['id']]);
        $counts['ntn']++;
    } else {
        $counts['skipped']++;
    }
}
echo "  {$counts['ntn']} NTNs and {$counts['cnic']} CNICs filled; {$counts['skipped']} login IDs not in either shape left alone\n";

echo "\nDone.\n";
