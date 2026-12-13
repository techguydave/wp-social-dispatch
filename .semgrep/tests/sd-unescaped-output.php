<?php
// Fixture for .semgrep/rules/sd-unescaped-output.yml.

$name = get_option( 'sd_name' );
$item = array( 'title' => 'x' );

// ruleid: sd-unescaped-output
echo $name;

// ruleid: sd-unescaped-output
echo '<p>' . $item['title'] . '</p>';

// ruleid: sd-unescaped-output
echo get_the_title();

// ruleid: sd-unescaped-output
printf( '<a href="%s">', $name );

// ok: sd-unescaped-output
echo esc_html( $name );

// ok: sd-unescaped-output
echo '<p>' . esc_html( $item['title'] ) . '</p>';

// ok: sd-unescaped-output
printf( '<a href="%s">%s</a>', esc_url( $name ), esc_html__( 'Open', 'social-dispatch' ) );

// ok: sd-unescaped-output
echo absint( $name );

// ok: sd-unescaped-output
echo wp_kses_post( get_the_content() );

// ok: sd-unescaped-output
echo '<hr>';

// ok: sd-unescaped-output
printf( '%d items', intval( $name ) );

// ok: sd-unescaped-output
echo '<span>' . absint( $name ) . '</span>';
