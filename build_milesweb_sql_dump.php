<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require __DIR__.'/vendor/autoload.php';

$app = require __DIR__.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/** @var Connection $db */
$db = DB::connection('mysql');
$pdo = $db->getPdo();
$outputFile = __DIR__.'/database/milesweb_product_catalogue_dump.sql';

/**
 * Format a PHP scalar value as a MySQL-safe SQL literal.
 */
function sqlLiteral(PDO $pdo, mixed $value): string
{
    if ($value === null) {
        return 'NULL';
    }
    if (is_bool($value)) {
        return $value ? '1' : '0';
    }
    if (is_int($value) || is_float($value)) {
        return (string) $value;
    }

    return $pdo->quote((string) $value);
}

/**
 * Normalize a SHOW CREATE TABLE DDL statement for MilesWeb MySQL 5.7+ / 8.0+ / MariaDB 10.2+.
 */
function normalizeDdlForMilesWeb(string $ddl): string
{
    $ddl = preg_replace('/^CREATE TABLE `([^`]+)`/i', 'CREATE TABLE IF NOT EXISTS `$1`', $ddl) ?? $ddl;
    $ddl = str_replace('utf8mb4_0900_ai_ci', 'utf8mb4_unicode_ci', $ddl);
    $ddl = preg_replace('/\s+AUTO_INCREMENT=\d+/i', '', $ddl) ?? $ddl;

    return rtrim($ddl, "; \r\n").';';
}

/**
 * Build standard fallback master rows for tables that may be empty in local dev DB.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function fallbackStandardMasterRows(): array
{
    $nowStr = date('Y-m-d H:i:s');
    $nowIso = date('c');

    $hsnDefs = [
        ['id' => 'SYS_HSN_3208', 'code' => '3208', 'desc' => 'Paints & Varnishes (Synthetic Polymers in non-aqueous medium)', 'gst' => 1800],
        ['id' => 'SYS_HSN_3209', 'code' => '3209', 'desc' => 'Paints & Varnishes (Synthetic Polymers in aqueous medium - Emulsions & Distempers)', 'gst' => 1800],
        ['id' => 'SYS_HSN_3210', 'code' => '3210', 'desc' => 'Other Paints & Varnishes; Prepared Water Pigments', 'gst' => 1800],
        ['id' => 'SYS_HSN_3214', 'code' => '3214', 'desc' => 'Glaziers Putty, Grafting Putty, Wall Putty, Resin Cements', 'gst' => 1800],
        ['id' => 'SYS_HSN_3824', 'code' => '3824', 'desc' => 'Waterproofing Compounds, Chemical Additives & Binders', 'gst' => 1800],
        ['id' => 'SYS_HSN_6802', 'code' => '6802', 'desc' => 'Worked Monumental or Building Stone, Granite & Marble', 'gst' => 1800],
        ['id' => 'SYS_HSN_2517', 'code' => '2517', 'desc' => 'Pebbles, Gravel, Broken or Crushed Stone', 'gst' => 500],
        ['id' => 'SYS_HSN_2523', 'code' => '2523', 'desc' => 'Portland Cement, Aluminous Cement & Slag Cement', 'gst' => 2800],
        ['id' => 'SYS_HSN_7318', 'code' => '7318', 'desc' => 'Screws, Bolts, Nuts, Rivets & Washers', 'gst' => 1800],
        ['id' => 'SYS_HSN_8205', 'code' => '8205', 'desc' => 'Hand Tools, Brushes, Rollers & Painting Accessories', 'gst' => 1800],
    ];

    $hsnRows = [];
    foreach ($hsnDefs as $h) {
        $hsnRows[] = [
            'id' => $h['id'],
            'document_path' => "hsn_codes/{$h['id']}",
            'business_id' => null,
            'outlet_id' => null,
            'tenant_id' => null,
            'product_id' => null,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode([
                '_documentId' => $h['id'],
                'fields' => [
                    'hsnCodeId' => $h['id'],
                    'hsnCode' => $h['code'],
                    'description' => $h['desc'],
                    'gstRateBps' => $h['gst'],
                    'defaultGstRateBps' => $h['gst'],
                    'scopeType' => 'SYSTEM',
                    'status' => 'ACTIVE',
                    'createdAt' => $nowIso,
                    'updatedAt' => $nowIso,
                ],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'created_at' => $nowStr,
            'updated_at' => $nowStr,
        ];
    }

    $packDefs = [
        ['id' => 'SYS_PACK_50ML', 'size' => 0.05, 'unit' => 'SYS_UNIT_LITRE'],
        ['id' => 'SYS_PACK_100ML', 'size' => 0.1, 'unit' => 'SYS_UNIT_LITRE'],
        ['id' => 'SYS_PACK_200ML', 'size' => 0.2, 'unit' => 'SYS_UNIT_LITRE'],
        ['id' => 'SYS_PACK_500ML', 'size' => 0.5, 'unit' => 'SYS_UNIT_LITRE'],
        ['id' => 'SYS_PACK_1L', 'size' => 1, 'unit' => 'SYS_UNIT_LITRE'],
        ['id' => 'SYS_PACK_4L', 'size' => 4, 'unit' => 'SYS_UNIT_LITRE'],
        ['id' => 'SYS_PACK_10L', 'size' => 10, 'unit' => 'SYS_UNIT_LITRE'],
        ['id' => 'SYS_PACK_20L', 'size' => 20, 'unit' => 'SYS_UNIT_LITRE'],
        ['id' => 'SYS_PACK_500G', 'size' => 0.5, 'unit' => 'SYS_UNIT_KG'],
        ['id' => 'SYS_PACK_1KG', 'size' => 1, 'unit' => 'SYS_UNIT_KG'],
        ['id' => 'SYS_PACK_2KG', 'size' => 2, 'unit' => 'SYS_UNIT_KG'],
        ['id' => 'SYS_PACK_5KG', 'size' => 5, 'unit' => 'SYS_UNIT_KG'],
        ['id' => 'SYS_PACK_10KG', 'size' => 10, 'unit' => 'SYS_UNIT_KG'],
        ['id' => 'SYS_PACK_20KG', 'size' => 20, 'unit' => 'SYS_UNIT_KG'],
        ['id' => 'SYS_PACK_25KG', 'size' => 25, 'unit' => 'SYS_UNIT_KG'],
        ['id' => 'SYS_PACK_50KG', 'size' => 50, 'unit' => 'SYS_UNIT_KG'],
        ['id' => 'SYS_PACK_1PC', 'size' => 1, 'unit' => 'SYS_UNIT_PIECE'],
        ['id' => 'SYS_PACK_1BOX', 'size' => 1, 'unit' => 'SYS_UNIT_BOX'],
        ['id' => 'SYS_PACK_1SET', 'size' => 1, 'unit' => 'SYS_UNIT_SET'],
    ];

    $packRows = [];
    foreach ($packDefs as $ps) {
        $packRows[] = [
            'id' => $ps['id'],
            'document_path' => "pack_sizes/{$ps['id']}",
            'business_id' => null,
            'outlet_id' => null,
            'tenant_id' => null,
            'product_id' => null,
            'status' => 'ACTIVE',
            'is_deleted' => 0,
            'payload' => json_encode([
                '_documentId' => $ps['id'],
                'fields' => [
                    'packSizeId' => $ps['id'],
                    'size' => $ps['size'],
                    'unitId' => $ps['unit'],
                    'scopeType' => 'SYSTEM',
                    'status' => 'ACTIVE',
                    'createdAt' => $nowIso,
                    'updatedAt' => $nowIso,
                ],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'created_at' => $nowStr,
            'updated_at' => $nowStr,
        ];
    }

    $appConfigRows = [[
        'id' => 'system',
        'document_path' => 'app_config/system',
        'is_active' => 1,
        'status' => 'active',
        'is_deleted' => 0,
        'payload' => json_encode([
            '_documentId' => 'system',
            '_documentPath' => 'app_config/system',
            'fields' => [
                'isActive' => true,
                'status' => 'active',
                'maintenanceMessage' => null,
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        'created_at' => $nowStr,
        'updated_at' => $nowStr,
    ]];

    return [
        'hsn_codes' => $hsnRows,
        'pack_sizes' => $packRows,
        'app_config' => $appConfigRows,
    ];
}

// Strict whitelist: ONLY product catalogue and global master tables (no users, credentials, tenants, or operational data).
$masterTables = [
    'business_types',
    'business_sub_types',
    'business_subtype_masters',
    'business_type_outlet_type',
    'product_categories',
    'product_subcategories',
    'business_type_category',
    'brands',
    'brand_business_type',
    'brand_category',
    'units',
    'unit_conversions',
    'product_attributes',
    'product_attribute_options',
    'subcategory_attribute_templates',
    'category_specification_templates',
    'product_catalogue_releases',
    'central_product_master_verified',
    'central_product_variants',
    'hsn_codes',
    'pack_sizes',
    'roles',
    'permissions',
    'return_reasons',
    'app_remote_feature_flags',
    'app_config',
];

$fallbacks = fallbackStandardMasterRows();

$out = fopen($outputFile, 'w');
if ($out === false) {
    fwrite(STDERR, "Failed to open {$outputFile} for writing.\n");
    exit(1);
}

fwrite($out, "-- =========================================================================\n");
fwrite($out, "-- NUBIBILL ERP - PRODUCT CATALOGUE & MASTER TABLES DUMP (MILESWEB / CPANEL)\n");
fwrite($out, "-- Compatible with MySQL 5.7+ / MySQL 8.0+ / MariaDB 10.2+\n");
fwrite($out, '-- Generated: '.date('Y-m-d H:i:s')."\n");
fwrite($out, "-- Scope: Product catalogue & system master tables ONLY (zero user/tenant/credential records).\n");
fwrite($out, "-- Safe for fresh databases, re-imports, and existing migrated databases.\n");
fwrite($out, "-- =========================================================================\n\n");

fwrite($out, "SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0;\n");
fwrite($out, "SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n");
fwrite($out, "SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, AUTOCOMMIT=0;\n");
fwrite($out, "SET NAMES utf8mb4;\n\n");

// 1. Export DDL for every whitelisted master/catalogue table
foreach ($masterTables as $table) {
    if (! Schema::connection('mysql')->hasTable($table)) {
        fwrite(STDERR, "Warning: table {$table} does not exist in MySQL; skipping.\n");

        continue;
    }

    $ddlResult = $db->select("SHOW CREATE TABLE `{$table}`");
    $rawDdl = (string) ($ddlResult[0]->{'Create Table'} ?? '');
    $normalizedDdl = normalizeDdlForMilesWeb($rawDdl);

    fwrite($out, "-- --------------------------------------------------------\n");
    fwrite($out, "-- Table structure for `{$table}`\n");
    fwrite($out, "-- --------------------------------------------------------\n");
    fwrite($out, $normalizedDdl."\n\n");
}

fwrite($out, "START TRANSACTION;\n\n");

$summary = [];

// 2. Export strictly filtered SYSTEM / MASTER rows
foreach ($masterTables as $table) {
    if (! Schema::connection('mysql')->hasTable($table)) {
        continue;
    }

    $columnsInfo = $db->select("SHOW COLUMNS FROM `{$table}`");
    $columns = array_map(static fn (object $col): string => (string) $col->Field, $columnsInfo);
    $primaryKeys = [];
    foreach ($columnsInfo as $col) {
        if ((string) $col->Key === 'PRI') {
            $primaryKeys[] = (string) $col->Field;
        }
    }

    $query = $db->table($table);

    // Enforce system-only / non-tenant / non-user filters
    if (in_array('scope_type', $columns, true)) {
        $query->where('scope_type', 'SYSTEM');
    }
    if (in_array('business_id', $columns, true)) {
        $query->whereNull('business_id');
    }
    if (in_array('outlet_id', $columns, true)) {
        $query->whereNull('outlet_id');
    }
    if (in_array('tenant_id', $columns, true)) {
        $query->whereNull('tenant_id');
    }
    if ($table === 'unit_conversions') {
        $query->whereNull('product_id');
    }
    if ($table === 'return_reasons') {
        $query->where('is_system', 1)->whereNull('user_id');
    }
    if ($table === 'app_remote_feature_flags') {
        $query->whereNull('target_business_id');
    }

    if (! empty($primaryKeys)) {
        $query->orderBy($primaryKeys[0]);
    }

    $rows = $query->get()->map(static fn (object $row): array => (array) $row)->all();

    if (empty($rows) && isset($fallbacks[$table])) {
        $rows = $fallbacks[$table];
    }

    $summary[$table] = count($rows);

    if (empty($rows)) {
        continue;
    }

    if ($table === 'app_remote_feature_flags') {
        foreach ($rows as &$row) {
            $row['updated_by'] = null;
        }
        unset($row);
    }

    fwrite($out, "-- --------------------------------------------------------\n");
    fwrite($out, "-- Data for table `{$table}` (".count($rows)." rows)\n");
    fwrite($out, "-- --------------------------------------------------------\n");

    $columnListSql = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $columns));
    $updatableColumns = array_values(array_diff($columns, $primaryKeys));
    if (empty($updatableColumns)) {
        $updatableColumns = $columns;
    }
    $updateClause = implode(', ', array_map(static fn (string $c): string => "`{$c}`=VALUES(`{$c}`)", $updatableColumns));

    foreach (array_chunk($rows, 100) as $chunk) {
        fwrite($out, "INSERT INTO `{$table}` ({$columnListSql}) VALUES\n");
        $rowSqlList = [];
        foreach ($chunk as $row) {
            $vals = [];
            foreach ($columns as $col) {
                $vals[] = sqlLiteral($pdo, $row[$col] ?? null);
            }
            $rowSqlList[] = '  ('.implode(', ', $vals).')';
        }
        fwrite($out, implode(",\n", $rowSqlList)."\n");
        fwrite($out, "ON DUPLICATE KEY UPDATE {$updateClause};\n\n");
    }
}

fwrite($out, "COMMIT;\n");
fwrite($out, "SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS;\n");
fwrite($out, "SET SQL_MODE=@OLD_SQL_MODE;\n");
fwrite($out, "SET AUTOCOMMIT=@OLD_AUTOCOMMIT;\n\n");
fwrite($out, "-- =========================================================================\n");
fwrite($out, "-- END OF PRODUCT CATALOGUE & MASTER TABLES DUMP\n");
fwrite($out, "-- =========================================================================\n");

fclose($out);

$sizeMb = round((int) filesize($outputFile) / 1024 / 1024, 2);
echo "Generated {$outputFile} ({$sizeMb} MB)\n";
foreach ($summary as $tbl => $cnt) {
    echo sprintf("  %-35s %d rows\n", $tbl, $cnt);
}
