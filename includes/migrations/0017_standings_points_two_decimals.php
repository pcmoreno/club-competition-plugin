<?php

declare(strict_types=1);

// Store standings points to two decimals, so a bye worth 0.25 isn't saved as 0.3.
return function (wpdb $wpdb): void {
    $p = $wpdb->prefix . 'scs_';

    $scale = (int)$wpdb->get_var($wpdb->prepare(
        'SELECT NUMERIC_SCALE FROM information_schema.COLUMNS '
        . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s',
        $p . 'standings_snapshots',
        'classical_points'
    ));

    if ($scale < 2) {
        $wpdb->query("ALTER TABLE {$p}standings_snapshots MODIFY classical_points DECIMAL(8,2) NOT NULL DEFAULT 0");
    }
};
