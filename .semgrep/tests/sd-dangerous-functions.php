<?php
// Fixture for .semgrep/rules/sd-dangerous-functions.yml.

// ruleid: sd-no-unserialize
$data = unserialize( $raw );

// ruleid: sd-no-unserialize
$meta = maybe_unserialize( get_option( 'sd_x' ) );

// ok: sd-no-unserialize
$json = json_decode( $raw, true );

// ruleid: sd-no-eval-or-shell
eval( $code );

// ruleid: sd-no-eval-or-shell
$out = shell_exec( 'ls' );

// ruleid: sd-no-eval-or-shell
system( $cmd );

// ruleid: sd-no-eval-or-shell
$p = proc_open( $cmd, array(), $pipes );

// ok: sd-no-eval-or-shell
$executor = new Executor();
