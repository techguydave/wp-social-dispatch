<?php
// Fixture for .semgrep/rules/sd-wpdb-prepare.yml.

global $wpdb;
$id = $_GET['id'];

// ruleid: sd-wpdb-unprepared-query
$wpdb->query( "DELETE FROM {$wpdb->prefix}sd_targets WHERE id = $id" );

// ruleid: sd-wpdb-unprepared-query
$wpdb->get_results( 'SELECT * FROM t WHERE a = ' . $id );

$sql = $wpdb->prepare( 'SELECT * FROM t WHERE a = %d', $id );
// ruleid: sd-wpdb-unprepared-query
$wpdb->get_var( $sql );

// ok: sd-wpdb-unprepared-query
$wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM t WHERE a = %d', $id ) );

// ok: sd-wpdb-unprepared-query
$wpdb->query( 'SELECT 1' );
