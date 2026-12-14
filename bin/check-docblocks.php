<?php
/**
 * Fails the build when a PHP declaration breaks the commenting standard.
 *
 * CLAUDE.md asks that every PHP file starts with a docblock that has
 * `@package` and `@since`, and that every class, method, function, property,
 * constant and enum case has a docblock with `@since`. PHPCS checks that most
 * docblocks exist, but not constants and not `@since`; this script checks the
 * whole rule, so it holds without anyone having to remember it.
 *
 * Usage:
 *   php bin/check-docblocks.php <file or directory>...
 *
 * @package SocialDispatch\Tools
 * @since   0.2.0
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.WP.AlternativeFunctions -- CLI tool that runs without WordPress.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output, not HTML.

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

/**
 * Lists the PHP files under the given files and directories.
 *
 * @since 0.2.0
 *
 * @param array<int, string> $paths Files and directories.
 * @return list<string> PHP files, sorted.
 */
function socdis_docblocks_files( array $paths ): array {
	$files = array();
	foreach ( $paths as $path ) {
		if ( is_file( $path ) ) {
			$files[] = $path;
			continue;
		}
		if ( ! is_dir( $path ) ) {
			fwrite( STDERR, 'docblocks: no such file or directory: ' . $path . PHP_EOL );
			exit( 1 );
		}
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( $file instanceof SplFileInfo && $file->isFile() && 'php' === $file->getExtension() ) {
				$files[] = $file->getPathname();
			}
		}
	}
	sort( $files );
	return $files;
}

/**
 * Whether a token is one of the given kinds.
 *
 * @since 0.2.0
 *
 * @param array{0: int, 1: string, 2: int}|string $token A token from token_get_all().
 * @param array<int, int>                         $kinds Token IDs.
 * @return bool True when it is.
 */
function socdis_docblocks_is( array|string $token, array $kinds ): bool {
	return is_array( $token ) && in_array( $token[0], $kinds, true );
}

/**
 * Finds the docblock that belongs to the declaration at a position.
 *
 * Walks back over modifiers, types and attributes; anything else means the
 * declaration has no docblock of its own.
 *
 * @since 0.2.0
 *
 * @param list<array{0: int, 1: string, 2: int}|string> $tokens The file's tokens.
 * @param int                                           $index  Position of the declaring keyword or variable.
 * @return string|null The docblock, or null when there is none.
 */
function socdis_docblocks_before( array $tokens, int $index ): ?string {
	$skipped = array( T_WHITESPACE, T_PUBLIC, T_PRIVATE, T_PROTECTED, T_STATIC, T_FINAL, T_ABSTRACT, T_READONLY, T_VAR, T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_ARRAY, T_ATTRIBUTE, T_COMMENT );
	for ( $i = $index - 1; $i >= 0; $i-- ) {
		$token = $tokens[ $i ];
		if ( socdis_docblocks_is( $token, array( T_DOC_COMMENT ) ) ) {
			return is_array( $token ) ? $token[1] : null;
		}
		if ( ! socdis_docblocks_is( $token, $skipped ) && ! in_array( $token, array( '?', '|', ']', '\\' ), true ) ) {
			return null;
		}
	}
	return null;
}

/**
 * Whether the variable at a position declares a property (and is not a parameter or a variable in code).
 *
 * @since 0.2.0
 *
 * @param list<array{0: int, 1: string, 2: int}|string> $tokens The file's tokens.
 * @param int                                           $index  Position of the variable.
 * @return bool True for a property declaration.
 */
function socdis_docblocks_is_property( array $tokens, int $index ): bool {
	$modified = false;
	for ( $i = $index - 1; $i >= 0; $i-- ) {
		$token = $tokens[ $i ];
		if ( in_array( $token, array( ';', '{', '}' ), true ) ) {
			break;
		}
		if ( in_array( $token, array( '(', ',' ), true ) ) {
			// A promoted constructor parameter is documented by the constructor's `@param`.
			return false;
		}
		$modified = $modified || socdis_docblocks_is( $token, array( T_PUBLIC, T_PRIVATE, T_PROTECTED, T_STATIC, T_VAR, T_READONLY ) );
	}
	return $modified;
}

/**
 * Checks one file.
 *
 * @since 0.2.0
 *
 * @param string $file Path of a PHP file.
 * @return array{0: int, 1: list<string>} The number of declarations checked, and the problems found.
 */
function socdis_docblocks_check( string $file ): array {
	$tokens   = token_get_all( (string) file_get_contents( $file ) );
	$problems = array();
	$checked  = 0;

	$header = null;
	foreach ( $tokens as $token ) {
		if ( socdis_docblocks_is( $token, array( T_DOC_COMMENT ) ) ) {
			$header = is_array( $token ) ? $token[1] : null;
			break;
		}
		if ( ! socdis_docblocks_is( $token, array( T_OPEN_TAG, T_WHITESPACE, T_INLINE_HTML ) ) ) {
			break;
		}
	}
	if ( null === $header || ! str_contains( $header, '@package' ) || ! str_contains( $header, '@since' ) ) {
		$problems[] = $file . ': the file docblock is missing, or lacks @package or @since';
	}

	$depth       = 0;
	$class_depth = -1;
	foreach ( $tokens as $index => $token ) {
		if ( '{' === $token || socdis_docblocks_is( $token, array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ) ) ) {
			++$depth;
			continue;
		}
		if ( '}' === $token ) {
			--$depth;
			$class_depth = $depth <= $class_depth ? -1 : $class_depth;
			continue;
		}
		if ( ! is_array( $token ) ) {
			continue;
		}

		$in_class = $class_depth >= 0 && $depth === $class_depth + 1;
		$next     = $index + 1;
		while ( socdis_docblocks_is( $tokens[ $next ] ?? '', array( T_WHITESPACE ) ) ) {
			++$next;
		}
		$previous = $index - 1;
		while ( $previous > 0 && socdis_docblocks_is( $tokens[ $previous ], array( T_WHITESPACE ) ) ) {
			--$previous;
		}

		$what = null;
		if ( in_array( $token[0], array( T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM ), true ) ) {
			// Not `Name::class`, and not an anonymous class, which is an expression.
			if ( socdis_docblocks_is( $tokens[ $previous ], array( T_DOUBLE_COLON, T_NEW ) ) ) {
				continue;
			}
			$what        = 'class';
			$class_depth = $depth;
		} elseif ( T_FUNCTION === $token[0] && socdis_docblocks_is( $tokens[ $next ] ?? '', array( T_STRING ) ) ) {
			$name = $tokens[ $next ];
			$what = 'function ' . ( is_array( $name ) ? $name[1] : '' );
		} elseif ( T_CONST === $token[0] ) {
			$what = 'constant';
		} elseif ( T_CASE === $token[0] && $in_class ) {
			$what = 'enum case';
		} elseif ( T_VARIABLE === $token[0] && $in_class && socdis_docblocks_is_property( $tokens, $index ) ) {
			$what = 'property ' . $token[1];
		}
		if ( null === $what ) {
			continue;
		}

		++$checked;
		$docblock = socdis_docblocks_before( $tokens, $index );
		if ( null === $docblock ) {
			$problems[] = sprintf( '%s:%d: %s has no docblock', $file, $token[2], $what );
		} elseif ( ! str_contains( $docblock, '@since' ) ) {
			$problems[] = sprintf( '%s:%d: the docblock of %s has no @since', $file, $token[2], $what );
		}
	}
	return array( $checked, $problems );
}

$socdis_paths = array_values( array_slice( $argv, 1 ) );
if ( array() === $socdis_paths ) {
	fwrite( STDERR, 'usage: php bin/check-docblocks.php <file or directory>...' . PHP_EOL );
	exit( 1 );
}

$socdis_checked  = 0;
$socdis_problems = array();
foreach ( socdis_docblocks_files( $socdis_paths ) as $socdis_file ) {
	list( $socdis_count, $socdis_found ) = socdis_docblocks_check( $socdis_file );
	$socdis_checked                     += $socdis_count;
	$socdis_problems                     = array_merge( $socdis_problems, $socdis_found );
}

if ( array() !== $socdis_problems ) {
	fwrite( STDERR, implode( PHP_EOL, $socdis_problems ) . PHP_EOL );
	fwrite( STDERR, sprintf( 'docblocks: %d problems in %d declarations.', count( $socdis_problems ), $socdis_checked ) . PHP_EOL );
	exit( 1 );
}
echo sprintf( 'docblocks: %d declarations checked, all documented with @since.', $socdis_checked ) . PHP_EOL;
