<?php
// Fixture for .semgrep/rules/socdis-wpdb-prepare.yml.

global $wpdb;
$id = $_GET['id'];

// ruleid: socdis-wpdb-unprepared-query
$wpdb->query( "DELETE FROM {$wpdb->prefix}socdis_targets WHERE id = $id" );

// ruleid: socdis-wpdb-unprepared-query
$wpdb->get_results( 'SELECT * FROM t WHERE a = ' . $id );

$sql = $wpdb->prepare( 'SELECT * FROM t WHERE a = %d', $id );
// ruleid: socdis-wpdb-unprepared-query
$wpdb->get_var( $sql );

// ok: socdis-wpdb-unprepared-query
$wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM t WHERE a = %d', $id ) );

// ok: socdis-wpdb-unprepared-query
$wpdb->query( 'SELECT 1' );

// ok: socdis-wpdb-unprepared-query
$wpdb->query( $wpdb->prepare( 'DELETE FROM t WHERE a < %d', $id ) ?? '' );

// ruleid: socdis-wpdb-unprepared-query
$wpdb->query( $wpdb->prepare( 'DELETE FROM t WHERE a < %d', $id ) ?? $id );
