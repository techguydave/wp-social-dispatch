<?php
/**
 * Reads and checks commit messages written to Conventional Commits 1.0.0.
 *
 * The specification is at https://www.conventionalcommits.org/en/v1.0.0/.
 * A message is `<type>[(scope)][!]: <description>`, then an optional body and
 * optional footers. This file is both a library (bin/version.php loads it to
 * work out the next version and the changelog from the commits since the last
 * version bump) and a command that checks messages:
 *
 *   php bin/conventional-commits.php lint-file <path>          a commit message file (the commit-msg hook)
 *   php bin/conventional-commits.php lint-stdin                one message on STDIN (a pull request title)
 *   php bin/conventional-commits.php lint-range <base> <head>  every commit in base..head, merges left out
 *
 * What this project adds to the specification:
 *
 *   - Only the types in SOCDIS_COMMIT_TYPES are accepted, so a typing mistake
 *     such as `feet:` is caught instead of being left out of the changelog.
 *   - `perf` and `revert` count as a patch, like `fix`.
 *   - Merge commits are not checked: Git or GitHub writes their message, and
 *     the commits they bring were checked on their own.
 *
 * @package SocialDispatch\Tools
 * @since   1.3.1
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.WP.AlternativeFunctions -- CLI tool that runs without WordPress.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output, not HTML.
// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Reading the commits needs Git; this tool runs on a developer's machine and in CI, never on a site, and the command it runs is a constant.

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

/**
 * The accepted types, each with the changelog heading its commits are listed
 * under ('' for types that users do not see, which are left out).
 *
 * @since 1.3.1
 * @var array<string, string>
 */
const SOCDIS_COMMIT_TYPES = array(
	'feat'     => 'Added',
	'fix'      => 'Fixed',
	'perf'     => 'Changed',
	'revert'   => 'Reverted',
	'docs'     => '',
	'style'    => '',
	'refactor' => '',
	'test'     => '',
	'build'    => '',
	'ci'       => '',
	'chore'    => '',
);

/**
 * Changelog heading for breaking changes, listed before every other heading.
 *
 * @since 1.3.1
 * @var string
 */
const SOCDIS_COMMIT_BREAKING_HEADING = 'Breaking changes';

/**
 * Says whether a message is a merge commit's, which is not checked or listed.
 *
 * @since 1.3.1
 *
 * @param string $message The whole commit message.
 * @return bool True for a message Git or GitHub wrote for a merge.
 */
function socdis_commit_is_merge( string $message ): bool {
	return 1 === preg_match( '/^Merge (?:branch|branches|pull request|remote-tracking branch|tag|commit) /', $message );
}

/**
 * Parses a commit message.
 *
 * Follows the numbered rules of the specification: a type, an optional scope
 * in parentheses, an optional `!`, a colon and a space, then a description
 * (rules 1, 4 and 5); a body that starts after one blank line (rule 6);
 * a breaking change marked by `!` or by a `BREAKING CHANGE:` or
 * `BREAKING-CHANGE:` footer in upper case (rules 11 to 13 and 16). The type
 * and scope are read without regard to case (rule 15) and returned in lower
 * case.
 *
 * The details are the body's lines that say what changed, which the changelog
 * prints under the description. A squash merge fills the body with the pull
 * request's description, so the details stop where the part for reviewers
 * starts: at the first Markdown heading or horizontal rule, or at the footers.
 * HTML comments and the attribution lines that tools add are left out.
 *
 * @since 1.3.1
 *
 * @param string $message The whole commit message.
 * @return array{type: string, scope: string, breaking: bool, description: string, details: list<string>, notes: list<string>}|string
 *         The parts, or a sentence saying what is wrong.
 */
function socdis_commit_parse( string $message ): array|string {
	$lines  = explode( "\n", str_replace( "\r\n", "\n", rtrim( $message ) ) );
	$header = $lines[0];
	$types  = implode( ', ', array_keys( SOCDIS_COMMIT_TYPES ) );

	if ( 1 !== preg_match( '/^([A-Za-z]+)(?:\(([^()]*)\))?(!)?:(.*)$/', $header, $m, PREG_UNMATCHED_AS_NULL ) ) {
		return sprintf( 'the first line must be "<type>[(scope)][!]: <description>", with a type from: %s', $types );
	}
	$type  = strtolower( (string) $m[1] );
	$scope = $m[2];
	$rest  = (string) $m[4];
	if ( ! isset( SOCDIS_COMMIT_TYPES[ $type ] ) ) {
		return sprintf( 'unknown type "%s"; use one of: %s', $m[1], $types );
	}
	// A scope is a noun naming a part of the code base: one word, which may hold "-", "/", "." or "_".
	if ( null !== $scope && 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9._\/-]*$/', $scope ) ) {
		return sprintf( 'the scope "%s" must be one word naming a part of the code, such as "queue" or "rest-api"', $scope );
	}
	if ( 1 !== preg_match( '/^ \S/', $rest ) ) {
		return 'the colon after the type must be followed by one space and a description';
	}
	if ( isset( $lines[1] ) && '' !== trim( $lines[1] ) ) {
		return 'the second line must be blank: the body starts one blank line after the description';
	}

	$notes = array();
	$open  = false;
	$count = count( $lines );
	for ( $i = 1; $i < $count; $i++ ) {
		$line = $lines[ $i ];
		if ( 1 === preg_match( '/^BREAKING[ -]CHANGE: (\S.*)$/', $line, $n ) ) {
			$notes[] = $n[1];
			$open    = true;
			continue;
		}
		if ( 1 === preg_match( '/^breaking[ -]change\b/i', $line ) ) {
			return 'a breaking change footer must read "BREAKING CHANGE: <description>", in upper case, with a colon, a space and a description';
		}
		// A footer's value runs on until a blank line or the next footer (rule 10).
		if ( $open && '' !== trim( $line ) && 1 !== preg_match( '/^[A-Za-z][A-Za-z0-9-]*(?:: | #)/', $line ) ) {
			$notes[] = array_pop( $notes ) . ' ' . trim( $line );
			continue;
		}
		$open = false;
	}

	$details = array();
	for ( $i = 2; $i < $count; $i++ ) {
		$line = rtrim( (string) preg_replace( '/<!--.*?-->/', '', $lines[ $i ] ) );
		// A footer starts a paragraph (rule 8); a heading or a rule starts the part written for reviewers.
		if ( 1 === preg_match( '/^(?:#{1,6} |(?:-{3,}|\*{3,}|_{3,})$)/', $line ) || ( '' === trim( $lines[ $i - 1 ] ) && 1 === preg_match( '/^(?:BREAKING CHANGE|[A-Za-z][A-Za-z0-9-]*)(?:: \S| #\d)/', $line ) ) ) {
			break;
		}
		if ( '' === trim( $line ) || 1 === preg_match( '/^(?:_Requested by .*_|🤖 Generated with .*|https:\/\/claude\.ai\/code\/\S+)$/u', trim( $line ) ) ) {
			continue;
		}
		$details[] = $line;
	}

	return array(
		'type'        => $type,
		'scope'       => strtolower( (string) $scope ),
		'breaking'    => null !== $m[3] || array() !== $notes,
		'description' => trim( $rest ),
		'details'     => $details,
		'notes'       => $notes,
	);
}

/**
 * Gives the SemVer part a commit asks for.
 *
 * @since 1.3.1
 *
 * @param array{type: string, scope: string, breaking: bool, description: string, details: list<string>, notes: list<string>} $commit A parsed commit.
 * @return int 3 for major (a breaking change), 2 for minor (`feat`), 1 for patch (`fix`, `perf`, `revert`), 0 for none.
 */
function socdis_commit_level( array $commit ): int {
	if ( $commit['breaking'] ) {
		return 3;
	}
	return match ( $commit['type'] ) {
		'feat'                  => 2,
		'fix', 'perf', 'revert' => 1,
		default                 => 0,
	};
}

/**
 * Turns a commit's description, and its details, into a changelog entry.
 *
 * @since 1.3.1
 *
 * @param string             $text    The description, or the text of a breaking change footer.
 * @param string             $scope   The commit's scope ('' when none).
 * @param array<int, string> $details The commit's details, printed under the entry (none for a footer's text).
 * @return string A Markdown list item, with its details indented under it.
 */
function socdis_commit_changelog_line( string $text, string $scope, array $details = array() ): string {
	// GitHub appends the pull request number to a squash merge's title.
	$text = trim( (string) preg_replace( '/\s*\(#\d+\)$/', '', $text ) );
	// Markdown joins an indented line to the entry's own sentence, so that sentence has to end.
	if ( array() !== $details && 1 !== preg_match( '/[.:!?]$/', $text ) ) {
		$text .= '.';
	}
	$line = '' !== $scope && 'security' !== $scope ? '- **' . $scope . ':** ' . $text : '- ' . ucfirst( $text );
	foreach ( $details as $detail ) {
		$line .= "\n  " . $detail;
	}
	return $line;
}

/**
 * Groups parsed commits under changelog headings, oldest commit first.
 *
 * Each entry is the commit's description with the details from its body under
 * it. A breaking change is listed under its own heading, with the text of its
 * `BREAKING CHANGE:` footer, or its description when it has only a `!`. A
 * `fix` with the scope `security` is listed under "Security".
 *
 * @since 1.3.1
 *
 * @param list<array{type: string, scope: string, breaking: bool, description: string, details: list<string>, notes: list<string>}> $commits Parsed commits, oldest first.
 * @return array<string, list<string>> Heading => Markdown list items.
 */
function socdis_commit_changelog_groups( array $commits ): array {
	$groups = array();
	foreach ( $commits as $commit ) {
		$heading = SOCDIS_COMMIT_TYPES[ $commit['type'] ];
		if ( 'fix' === $commit['type'] && 'security' === $commit['scope'] ) {
			$heading = 'Security';
		}
		foreach ( $commit['notes'] as $note ) {
			$groups[ SOCDIS_COMMIT_BREAKING_HEADING ][] = socdis_commit_changelog_line( $note, $commit['scope'] );
		}
		if ( $commit['breaking'] && array() === $commit['notes'] ) {
			// With only a "!", the description is the description of the breaking change (rule 13).
			$groups[ SOCDIS_COMMIT_BREAKING_HEADING ][] = socdis_commit_changelog_line( $commit['description'], $commit['scope'], $commit['details'] );
			continue;
		}
		if ( '' !== $heading ) {
			$groups[ $heading ][] = socdis_commit_changelog_line( $commit['description'], $commit['scope'], $commit['details'] );
		}
	}
	return $groups;
}

/**
 * Lists the commits between two revisions, oldest first, without merge commits.
 *
 * With no base, the base is the last version bump: the newest commit that
 * changed the `Version:` line of social-dispatch.php. Tags are not used for
 * that, because a stable release is tagged on `main`, and a stable version
 * waits on `dev` without a tag until it is promoted.
 *
 * The command is a constant: the revisions reach Git through environment
 * variables that the shell expands inside double quotes, so nothing in them
 * is ever read as part of the command.
 *
 * @since 1.3.1
 *
 * @param string $repo Directory of the repository.
 * @param string $base The revision to start after, or '' for the last version bump.
 * @param string $head The last revision to list.
 * @return list<array{hash: string, message: string}>|null The commits, or null when Git failed, or
 *         when the last bump cannot be known (no history, or a shallow clone, whose oldest
 *         commit looks as if it added every line, the Version line included).
 */
function socdis_commit_log( string $repo, string $base, string $head ): ?array {
	$pipes   = array();
	$process = proc_open(
		'if [ -z "$SOCDIS_LOG_BASE" ]; then [ "$(git rev-parse --is-shallow-repository)" = false ] || exit 3; SOCDIS_LOG_BASE="$(git log -1 --format=%H "-G^[[:space:]]*\*[[:space:]]*Version:" "$SOCDIS_LOG_HEAD" -- social-dispatch.php)"; [ -n "$SOCDIS_LOG_BASE" ] || exit 3; fi; exec git log --no-merges --reverse --format=%H%x1f%B%x1e "$SOCDIS_LOG_BASE..$SOCDIS_LOG_HEAD" --',
		array(
			1 => array( 'pipe', 'w' ),
			2 => array( 'file', '/dev/null', 'w' ),
		),
		$pipes,
		$repo,
		array_merge(
			getenv(),
			array(
				'SOCDIS_LOG_BASE' => $base,
				'SOCDIS_LOG_HEAD' => $head,
			)
		)
	);
	if ( ! is_resource( $process ) ) {
		return null;
	}
	$output = stream_get_contents( $pipes[1] );
	fclose( $pipes[1] );
	if ( 0 !== proc_close( $process ) || false === $output ) {
		return null;
	}

	$commits = array();
	foreach ( explode( "\x1e", $output ) as $record ) {
		$fields = explode( "\x1f", ltrim( $record, "\n" ), 2 );
		if ( 2 === count( $fields ) ) {
			$commits[] = array(
				'hash'    => $fields[0],
				'message' => rtrim( $fields[1] ),
			);
		}
	}
	return $commits;
}

/**
 * Checks one message and reports what is wrong with it.
 *
 * @since 1.3.1
 *
 * @param string $message The whole message.
 * @param string $label   What the message is, for the error ("commit abc1234", "the title").
 * @return bool True when the message is accepted.
 */
function socdis_commit_lint( string $message, string $label ): bool {
	if ( socdis_commit_is_merge( $message ) ) {
		return true;
	}
	$parsed = socdis_commit_parse( $message );
	if ( is_array( $parsed ) ) {
		return true;
	}
	fwrite( STDERR, sprintf( "conventional-commits: %s is not a Conventional Commit: %s\n    %s\n", $label, $parsed, strtok( $message, "\n" ) ) );
	return false;
}

/**
 * Runs the command line.
 *
 * @since 1.3.1
 *
 * @param array<int, string> $args The arguments after the script's name.
 * @return int The exit code.
 */
function socdis_commit_main( array $args ): int {
	$help = "See docs/DEVELOPMENT.md, \"Commit messages\". Examples:\n    feat(queue): add a retry button\n    fix: keep the schedule when a post is edited\n    feat!: remove the /queue route\n";
	switch ( $args[0] ?? '' ) {
		case 'lint-file':
			$text = file_get_contents( $args[1] ?? '' );
			if ( false === $text ) {
				fwrite( STDERR, "conventional-commits: cannot read the message file\n" );
				return 1;
			}
			// Git removes these itself after the hook: everything from the scissors line, and comment lines.
			$text = (string) preg_replace( '/^# -{24} >8 -{24}\n.*/ms', '', $text );
			$text = trim( (string) preg_replace( '/^#.*\n?/m', '', $text ) );
			// Git refuses an empty message itself; "fixup!" and "squash!" commits are folded away by a rebase.
			if ( '' === $text || 1 === preg_match( '/^(?:fixup|squash|amend)! /', $text ) || socdis_commit_lint( $text, 'the commit message' ) ) {
				return 0;
			}
			fwrite( STDERR, $help );
			return 1;

		case 'lint-stdin':
			$text = trim( (string) stream_get_contents( STDIN ) );
			if ( socdis_commit_lint( $text, 'the title' ) ) {
				echo "conventional-commits: the title is a Conventional Commit.\n";
				return 0;
			}
			fwrite( STDERR, $help );
			return 1;

		case 'lint-range':
			if ( ! isset( $args[1], $args[2] ) ) {
				break;
			}
			$commits = socdis_commit_log( dirname( __DIR__ ), $args[1], $args[2] );
			if ( null === $commits ) {
				fwrite( STDERR, "conventional-commits: git could not list the commits\n" );
				return 1;
			}
			$bad = 0;
			foreach ( $commits as $commit ) {
				$bad += socdis_commit_lint( $commit['message'], 'commit ' . substr( $commit['hash'], 0, 7 ) ) ? 0 : 1;
			}
			if ( 0 === $bad ) {
				printf( "conventional-commits: %d commit(s) checked, all are Conventional Commits.\n", count( $commits ) );
				return 0;
			}
			fwrite( STDERR, $help );
			return 1;
	}
	fwrite( STDERR, "usage: conventional-commits.php lint-file <path> | lint-stdin | lint-range <base> <head>\n" );
	return 1;
}

// Run the command only when this file is the script, not when bin/version.php loads it.
if ( isset( $argv[0] ) && realpath( $argv[0] ) === __FILE__ ) {
	exit( socdis_commit_main( array_slice( $argv, 1 ) ) );
}
