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
	 * Every row of the printed table: grant letters and the 29 cells.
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
	 * Rule: the document lists all 32 combinations of the five grants.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_document_has_every_combination(): void {
		$this->assertCount( 32, self::document_rows() );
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
		$this->assertCount( 29, $matches );
		$this->assertCount( 29, $columns );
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
	 * @param bool[] $cells   The 29 printed cells.
	 * @return void
	 */
	public function test_cells_match_the_document( string $letters, array $cells ): void {
		$grants = self::grants( $letters );
		$this->assertCount( 29, $cells );
		foreach ( TruthTable::columns() as $i => $column ) {
			$this->assertSame( $cells[ $i ], TruthTable::allows( $grants, $column[0], $column[1], true ), $letters . ' column ' . ( $i + 1 ) );
		}
	}

	/**
	 * Section 4.2 addition 1: without edit_post on the item, Create-based cells close and the rest stay open.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function test_create_paths_need_edit_post(): void {
		$create = new GrantSet( Action::Create );
		foreach ( TruthTable::columns() as $column ) {
			$this->assertFalse( TruthTable::allows( $create, $column[0], $column[1], false ), $column[0]->value . '@' . $column[1]->value );
		}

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
	 *
	 * @return void
	 */
	public function test_rules_list_paths_per_column(): void {
		$rules = TruthTable::rules();
		$this->assertCount( 29, $rules );

		$this->assertSame( TargetAbility::ViewContent, $rules[0]['ability'] );
		$this->assertSame( State::Draft, $rules[0]['state'] );
		$this->assertSame(
			array(
				array(
					'actions'         => array( Action::Create ),
					'needs_item_edit' => true,
				),
			),
			$rules[0]['paths']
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

		foreach ( $rules as $rule ) {
			$this->assertNotSame( array(), $rule['paths'], $rule['ability']->value );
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
