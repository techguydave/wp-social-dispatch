<?php
/**
 * Unit tests for the permission truth table.
 *
 * @package SocialDispatch\Tests
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Permissions;

use PHPUnit\Framework\TestCase;
use SocialDispatch\Permissions\Action;
use SocialDispatch\Permissions\GrantSet;
use SocialDispatch\Permissions\TargetAbility;
use SocialDispatch\Permissions\TruthTable;
use SocialDispatch\Workflow\State;

/**
 * Protects ARCHITECTURE.md section 4.3 by reading the printed table and
 * checking every cell against TruthTable, so the two cannot drift.
 *
 * @since 0.2.0
 * @covers \SocialDispatch\Permissions\TruthTable
 */
final class TruthTableTest extends TestCase {

	/**
	 * Reads the document.
	 *
	 * @since 0.2.0
	 *
	 * @return string The architecture document.
	 */
	private static function document(): string {
		$doc = file_get_contents( dirname( __DIR__, 4 ) . '/docs/ARCHITECTURE.md' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file, no WordPress in the unit suite.
		return false === $doc ? '' : $doc;
	}

	/**
	 * Every row of the printed table: grant letters and the 30 cells.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{0: string, 1: list<bool>}> Rows keyed by grant letters.
	 */
	public static function document_rows(): array {
		preg_match_all( '/^\| `([A-Za-z]+)` \|((?: [Y·] \|)+)$/mu', self::document(), $matches, PREG_SET_ORDER );
		$rows = array();
		foreach ( $matches as $match ) {
			$cells = array();
			foreach ( explode( '|', trim( $match[2], ' |' ) ) as $cell ) {
				$cells[] = 'Y' === trim( $cell );
			}
			$rows[ $match[1] ] = array( $match[1], $cells );
		}
		return $rows;
	}

	/**
	 * Rule: the document lists all 32 combinations of the five rights that act, and View on its own.
	 *
	 * @since 0.2.0
	 * @since 2.1.0 And View.
	 *
	 * @return void
	 */
	public function test_document_has_every_combination(): void {
		$rows = self::document_rows();
		$this->assertCount( 33, $rows );
		$this->assertArrayHasKey( 'V', $rows );
	}

	/**
	 * Rule (since 2.1.0): every right includes View, so adding View to any printed row changes none of its cells.
	 *
	 * @since 2.1.0
	 * @dataProvider document_rows
	 *
	 * @param string $letters Grant letters such as "CS", or "none".
	 * @return void
	 */
	public function test_view_adds_nothing_to_another_right( string $letters ): void {
		if ( 'none' === $letters || 'V' === $letters ) {
			$this->assertSame( 'none' === $letters, self::grants( $letters )->is_empty() );
			return;
		}
		$plain = self::grants( $letters );
		$with  = self::grants( $letters . 'V' );
		$this->assertSame( $plain->names(), $with->names() );
		foreach ( TruthTable::columns() as $i => $column ) {
			foreach ( array( true, false ) as $can_edit ) {
				$this->assertSame( TruthTable::allows( $plain, $column[0], $column[1], $can_edit ), TruthTable::allows( $with, $column[0], $column[1], $can_edit ), $letters . ' column ' . ( $i + 1 ) );
			}
		}
	}

	/**
	 * Rule (since 2.1.0): View shows a post from the moment it is submitted, never a draft, and allows nothing else.
	 *
	 * @since 2.1.0
	 *
	 * @return void
	 */
	public function test_view_only_looks_at_submitted_posts(): void {
		$view = new GrantSet( Action::View );
		foreach ( TruthTable::columns() as $column ) {
			$expected = TargetAbility::ViewContent === $column[0] && State::Draft !== $column[1];
			foreach ( array( true, false ) as $can_edit ) {
				$this->assertSame( $expected, TruthTable::allows( $view, $column[0], $column[1], $can_edit ), $column[0]->value . '@' . $column[1]->value );
			}
		}
	}

	/**
	 * Rule: the column list matches the document's numbered column legend.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_columns_match_the_legend(): void {
		preg_match_all( '/^- \*\*(\d+)\*\* `([a-z_]+)` in `([a-z_]+)`$/m', self::document(), $matches, PREG_SET_ORDER );
		$columns = TruthTable::columns();
		$this->assertCount( 30, $matches );
		$this->assertCount( 30, $columns );
		foreach ( $matches as $i => $match ) {
			$this->assertSame( (string) ( $i + 1 ), $match[1] );
			$this->assertSame( $match[2], $columns[ $i ][0]->value );
			$this->assertSame( $match[3], $columns[ $i ][1]->value );
		}
	}

	/**
	 * Section 4.3: every cell of the printed table, for a user who can edit the item.
	 *
	 * @since 0.2.0
	 * @dataProvider document_rows
	 *
	 * @param string $letters Grant letters such as "CS", or "none".
	 * @param bool[] $cells   The 30 printed cells.
	 * @return void
	 */
	public function test_cells_match_the_document( string $letters, array $cells ): void {
		$grants = self::grants( $letters );
		$this->assertCount( 30, $cells );
		foreach ( TruthTable::columns() as $i => $column ) {
			$this->assertSame( $cells[ $i ], TruthTable::allows( $grants, $column[0], $column[1], true ), $letters . ' column ' . ( $i + 1 ) );
		}
	}

	/**
	 * Section 4.2 addition 1: without edit_post on the item, Create-based cells close and the rest stay open.
	 *
	 * @since 0.2.0
	 * @since 2.1.0 What Create's View shows stays open.
	 *
	 * @return void
	 */
	public function test_create_paths_need_edit_post(): void {
		$create = new GrantSet( Action::Create );
		foreach ( TruthTable::columns() as $column ) {
			// Since 2.1.0 Create includes View, which shows a submitted post without edit_post; everything else Create opens needs it.
			$through_view = TargetAbility::ViewContent === $column[0] && State::Draft !== $column[1];
			$this->assertSame( $through_view, TruthTable::allows( $create, $column[0], $column[1], false ), $column[0]->value . '@' . $column[1]->value );
		}
		$this->assertFalse( TruthTable::allows( $create, TargetAbility::ViewContent, State::Draft, false ), 'Section 4.2 addition 1: a colleague\'s draft stays closed.' );

		$send = new GrantSet( Action::Send );
		$this->assertFalse( TruthTable::allows( $send, TargetAbility::Send, State::Draft, false ), 'Sending a draft is Create-style.' );
		$this->assertTrue( TruthTable::allows( $send, TargetAbility::Reschedule, State::Scheduled, false ) );
		$this->assertTrue( TruthTable::allows( $send, TargetAbility::Unschedule, State::Scheduled, false ) );
		$this->assertTrue( TruthTable::allows( $send, TargetAbility::Retry, State::Failed, false ) );
		$this->assertTrue( TruthTable::allows( $send, TargetAbility::Reschedule, State::Approved, false ) );

		$approve = new GrantSet( Action::Approve );
		$this->assertTrue( TruthTable::allows( $approve, TargetAbility::Approve, State::PendingApproval, false ), 'Example 4: Raj needs no edit_post.' );
		$this->assertTrue( TruthTable::allows( new GrantSet( Action::Manage ), TargetAbility::EditContent, State::Sent, false ) );
		$this->assertTrue( TruthTable::allows( new GrantSet( Action::Delete ), TargetAbility::Delete, State::Sent, false ) );
		$this->assertTrue( TruthTable::allows( new GrantSet( Action::Delete, Action::Approve ), TargetAbility::DeleteAndRepost, State::Sent, false ) );

		// Cells that Create also opens: a closed Create path must not close the other ways in (Example 4: Raj reads and corrects what he approves; a manager sees the live post).
		$this->assertTrue( TruthTable::allows( $approve, TargetAbility::ViewContent, State::PendingApproval, false ) );
		$this->assertTrue( TruthTable::allows( $approve, TargetAbility::EditContent, State::PendingApproval, false ) );
		$this->assertTrue( TruthTable::allows( new GrantSet( Action::Manage ), TargetAbility::ViewContent, State::Sent, false ) );
		$this->assertTrue( TruthTable::allows( new GrantSet( Action::Manage ), TargetAbility::ViewContent, State::Scheduled, false ) );
		$this->assertTrue( TruthTable::allows( new GrantSet( Action::Delete ), TargetAbility::ViewContent, State::Deleted, false ) );
		$this->assertTrue( TruthTable::allows( new GrantSet( Action::Create, Action::Approve ), TargetAbility::ViewContent, State::PendingApproval, false ) );
		$this->assertFalse( TruthTable::allows( new GrantSet( Action::Create, Action::Approve ), TargetAbility::ViewContent, State::Draft, false ), 'Approve opens nothing before a post is submitted.' );
		$this->assertFalse( TruthTable::allows( new GrantSet( Action::View, Action::Approve, Action::Manage, Action::Delete ), TargetAbility::ViewContent, State::Draft, false ), 'Nothing but Create opens a draft.' );
	}

	/**
	 * Rule: pairs that are not columns, such as approving a draft, are never allowed.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_cells_outside_the_table_are_denied(): void {
		$all = new GrantSet( ...Action::cases() );
		$this->assertFalse( TruthTable::allows( $all, TargetAbility::Approve, State::Draft, true ) );
		$this->assertFalse( TruthTable::allows( $all, TargetAbility::Send, State::Sent, true ) );
		$this->assertFalse( TruthTable::allows( $all, TargetAbility::EditContent, State::Scheduled, true ) );
		$this->assertFalse( TruthTable::allows( $all, TargetAbility::Delete, State::Deleted, true ) );
	}

	/**
	 * Rule list shape: every column appears once, with the paths that open it.
	 *
	 * @since 0.2.0
	 * @since 2.2.0 The last column is `remove` in `draft`.
	 *
	 * @return void
	 */
	public function test_rules_list_paths_per_column(): void {
		$rules = TruthTable::rules();
		$this->assertCount( 30, $rules );

		$this->assertSame( TargetAbility::ViewContent, $rules[0]['ability'] );
		$this->assertSame( State::Draft, $rules[0]['state'] );
		$this->assertSame(
			array(
				array(
					'actions'         => array( Action::Create ),
					'needs_item_edit' => true,
				),
			),
			$rules[0]['paths'],
			'Since 2.1.0 View shows no draft.'
		);
		$this->assertSame(
			array(
				'actions'         => array( Action::View ),
				'needs_item_edit' => false,
			),
			$rules[1]['paths'][0],
			'View is the first way to a submitted post.'
		);

		$last = $rules[28];
		$this->assertSame( TargetAbility::DeleteAndRepost, $last['ability'] );
		$this->assertSame(
			array(
				array(
					'actions'         => array( Action::Delete, Action::Send ),
					'needs_item_edit' => false,
				),
				array(
					'actions'         => array( Action::Delete, Action::Approve ),
					'needs_item_edit' => false,
				),
			),
			$last['paths']
		);

		$removal = $rules[29];
		$this->assertSame( TargetAbility::Remove, $removal['ability'] );
		$this->assertSame( State::Draft, $removal['state'] );
		$this->assertSame(
			array(
				array(
					'actions'         => array( Action::Create ),
					'needs_item_edit' => true,
				),
			),
			$removal['paths'],
			'Since 2.2.0: only Create, on the user\'s own item, takes a draft off again.'
		);

		foreach ( $rules as $rule ) {
			$this->assertNotSame( array(), $rule['paths'], $rule['ability']->value );
		}
	}

	/**
	 * Rule (T20, since 2.2.0): a draft is taken off its item by whoever could have added it, and by nobody else; nothing but a draft can go.
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public function test_only_create_on_the_own_item_removes_a_draft(): void {
		$this->assertTrue( TruthTable::allows( new GrantSet( Action::Create ), TargetAbility::Remove, State::Draft, true ) );
		$this->assertTrue( TruthTable::allows( new GrantSet( Action::Send ), TargetAbility::Remove, State::Draft, true ), 'Send includes Create.' );
		$this->assertFalse( TruthTable::allows( new GrantSet( Action::Create ), TargetAbility::Remove, State::Draft, false ), 'A colleague\'s draft is not theirs to remove.' );
		$this->assertFalse( TruthTable::allows( new GrantSet( Action::View, Action::Approve, Action::Manage, Action::Delete ), TargetAbility::Remove, State::Draft, true ), 'No other right removes a draft.' );

		$all = new GrantSet( ...Action::cases() );
		foreach ( State::cases() as $state ) {
			$this->assertSame( State::Draft === $state, TruthTable::allows( $all, TargetAbility::Remove, $state, true ), $state->value );
		}
	}

	/**
	 * Builds a grant set from letters.
	 *
	 * @since 0.2.0
	 *
	 * @param string $letters Letters such as "CSA", or "none".
	 * @return GrantSet The grants.
	 */
	private static function grants( string $letters ): GrantSet {
		$map     = array(
			'V' => Action::View,
			'C' => Action::Create,
			'S' => Action::Send,
			'A' => Action::Approve,
			'M' => Action::Manage,
			'D' => Action::Delete,
		);
		$actions = array();
		foreach ( 'none' === $letters ? array() : str_split( $letters ) as $letter ) {
			$actions[] = $map[ $letter ];
		}
		return new GrantSet( ...$actions );
	}
}
