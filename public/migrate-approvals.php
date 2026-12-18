<?php
/**
 * migrate-approvals.php — the approvals table: drafts (WhatsApp replies,
 * emails, letters) that wait for a person to approve them before anything is
 * sent to a client.
 *
 * Safe to re-run: CREATE TABLE IF NOT EXISTS, nothing dropped or rewritten.
 *
 * Run once after deploying: /migrate-approvals.php?secret=<deploy secret>
 */
set_time_limit(120);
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

$columns = "
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `kind` VARCHAR(30) NOT NULL,
    `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
    `task_id` BIGINT UNSIGNED NULL,
    `client_id` BIGINT UNSIGNED NULL,
    `channel_ref` LONGTEXT NULL,
    `title` VARCHAR(255) NOT NULL,
    `context` TEXT NULL,
    `draft_body` TEXT NOT NULL,
    `final_body` TEXT NULL,
    `attachments` LONGTEXT NULL,
    `created_by` VARCHAR(100) NOT NULL DEFAULT 'claude-triage',
    `decided_by` BIGINT UNSIGNED NULL,
    `decided_at` TIMESTAMP NULL,
    `sent_at` TIMESTAMP NULL,
    `error` TEXT NULL,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    INDEX `approvals_status_created_at_index` (`status`, `created_at`),
    INDEX `approvals_task_id_index` (`task_id`),
    INDEX `approvals_client_id_index` (`client_id`)";

$keys = ",
    CONSTRAINT `approvals_task_id_foreign` FOREIGN KEY (`task_id`) REFERENCES `tasks` (`id`) ON DELETE SET NULL,
    CONSTRAINT `approvals_client_id_foreign` FOREIGN KEY (`client_id`) REFERENCES `clients` (`id`) ON DELETE SET NULL,
    CONSTRAINT `approvals_decided_by_foreign` FOREIGN KEY (`decided_by`) REFERENCES `users` (`id`) ON DELETE SET NULL";

try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `approvals` ({$columns}{$keys}) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "approvals table ready (with foreign keys)\n";
} catch (PDOException $e) {
    // An older table engine or column type elsewhere can refuse the keys;
    // the app does not depend on them, so fall back to plain indexes.
    $pdo->exec("CREATE TABLE IF NOT EXISTS `approvals` ({$columns}) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "approvals table ready (indexes only: " . $e->getMessage() . ")\n";
}

echo "\nDone.\n";
