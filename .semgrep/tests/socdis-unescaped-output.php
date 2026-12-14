<?php
// Fixture for .semgrep/rules/socdis-unescaped-output.yml.

$name = get_option( 'socdis_name' );
$item = array( 'title' => 'x' );

// ruleid: socdis-unescaped-output
echo $name;

// ruleid: socdis-unescaped-output
echo '<p>' . $item['title'] . '</p>';

// ruleid: socdis-unescaped-output
echo get_the_title();

// ruleid: socdis-unescaped-output
printf( '<a href="%s">', $name );

// ok: socdis-unescaped-output
echo esc_html( $name );

// ok: socdis-unescaped-output
echo '<p>' . esc_html( $item['title'] ) . '</p>';

// ok: socdis-unescaped-output
printf( '<a href="%s">%s</a>', esc_url( $name ), esc_html__( 'Open', 'social-dispatch' ) );

// ok: socdis-unescaped-output
echo absint( $name );

// ok: socdis-unescaped-output
echo wp_kses_post( get_the_content() );

// ok: socdis-unescaped-output
echo '<hr>';

// ok: socdis-unescaped-output
printf( '%d items', intval( $name ) );

// ok: socdis-unescaped-output
echo '<span>' . absint( $name ) . '</span>';
