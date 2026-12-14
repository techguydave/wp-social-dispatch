<?php
// Fixture for .semgrep/rules/socdis-dangerous-functions.yml.

// ruleid: socdis-no-unserialize
$data = unserialize( $raw );

// ruleid: socdis-no-unserialize
$meta = maybe_unserialize( get_option( 'socdis_x' ) );

// ok: socdis-no-unserialize
$json = json_decode( $raw, true );

// ruleid: socdis-no-eval-or-shell
eval( $code );

// ruleid: socdis-no-eval-or-shell
$out = shell_exec( 'ls' );

// ruleid: socdis-no-eval-or-shell
system( $cmd );

// ruleid: socdis-no-eval-or-shell
$p = proc_open( $cmd, array(), $pipes );

// ok: socdis-no-eval-or-shell
$executor = new Executor();
