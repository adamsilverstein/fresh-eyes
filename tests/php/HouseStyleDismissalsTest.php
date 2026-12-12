<?php
/**
 * Tests for House_Style_Dismissals.
 *
 * @package AI_Feedback\Tests
 */

namespace AI_Feedback\Tests;

use PHPUnit\Framework\TestCase;
use AI_Feedback\House_Style;
use AI_Feedback\House_Style_Dismissals;

require_once __DIR__ . '/house-style-mocks.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-house-style-dismissals.php';

/**
 * Dismissal counts per kind, and the offer to stop flagging a kind.
 */
class HouseStyleDismissalsTest extends TestCase {

	/**
	 * ID of the acting user.
	 */
	private const USER_ID = 7;

	/**
	 * The wpdb in place before the test.
	 *
	 * @var mixed
	 */
	private mixed $previous_wpdb = null;

	/**
	 * Reset stored options, meta and the acting user.
	 */
	protected function setUp(): void {
		$this->previous_wpdb             = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']                 = new \House_Style_Test_WPDB();
		$GLOBALS['test_blog_id']         = 1;
		$GLOBALS['test_options']         = array();
		$GLOBALS['test_user_meta']       = array();
		$GLOBALS['test_comment_meta']    = array();
		$GLOBALS['test_current_user_id'] = self::USER_ID;
	}

	/**
	 * Clean up globals.
	 */
	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		unset(
			$GLOBALS['test_blog_id'],
			$GLOBALS['test_options'],
			$GLOBALS['test_user_meta'],
			$GLOBALS['test_comment_meta'],
			$GLOBALS['test_current_user_id'],
			$GLOBALS['test_filter_results'],
			$GLOBALS['test_user_emails']
		);
	}

	/**
	 * Give notes a kind.
	 *
	 * @param string $kind     Kind.
	 * @param int    ...$notes Note IDs.
	 */
	private function give_kind( string $kind, int ...$notes ): void {
		foreach ( $notes as $note_id ) {
			$GLOBALS['test_comment_meta'][ $note_id ][ House_Style_Dismissals::NOTE_META_KEY ] = $kind;
		}
	}

	/**
	 * A kind is made single-line plain text and capped in length.
	 */
	public function test_sanitize_kind(): void {
		$this->assertSame( 'passive voice', House_Style_Dismissals::sanitize_kind( " <b>passive</b>\nvoice. " ) );
		$this->assertSame( "the 'Oxford' comma", House_Style_Dismissals::sanitize_kind( 'the "Oxford" comma' ) );
		$this->assertSame( '', House_Style_Dismissals::sanitize_kind( str_repeat( 'a', House_Style_Dismissals::MAX_KIND_LENGTH + 1 ) ) );
		$this->assertSame( '', House_Style_Dismissals::sanitize_kind( array( 'kind' ) ) );
	}

	/**
	 * The offer comes with the third dismissal of a kind, across posts.
	 */
	public function test_offer_after_three_dismissals(): void {
		$this->give_kind( 'passive voice', 11, 12 );
		$this->give_kind( 'Passive  Voice', 13 );

		$this->assertNull( House_Style_Dismissals::record( 11 ) );
		$this->assertNull( House_Style_Dismissals::record( 12 ) );
		$offer = House_Style_Dismissals::record( 13 );

		$this->assertSame(
			array(
				'kind'  => 'Passive Voice',
				'text'  => "Don't flag Passive Voice.",
				'count' => 3,
			),
			$offer
		);
	}

	/**
	 * Dismissing the same note twice counts once.
	 */
	public function test_same_note_counts_once(): void {
		$this->give_kind( 'passive voice', 11, 12 );

		House_Style_Dismissals::record( 11 );
		House_Style_Dismissals::record( 11 );
		$this->assertNull( House_Style_Dismissals::record( 12 ) );
	}

	/**
	 * A dismissal saved by another request in the meantime is kept.
	 */
	public function test_concurrent_dismissal_kept(): void {
		$this->give_kind( 'passive voice', 11, 12, 13 );
		House_Style_Dismissals::record( 11 );

		// Another tab dismisses note 12 between this request's read and write.
		$GLOBALS['test_user_meta_race'] = static function (): void {
			House_Style_Dismissals::record( 12 );
		};
		$offer = House_Style_Dismissals::record( 13 );

		$this->assertArrayNotHasKey( 'test_user_meta_race', $GLOBALS );
		$this->assertSame( 3, $offer['count'] ?? null );
	}

	/**
	 * Notes without a kind and other kinds are not counted together.
	 */
	public function test_kinds_counted_apart(): void {
		$this->give_kind( 'passive voice', 11, 12 );
		$this->give_kind( 'title case headings', 13 );

		$this->assertNull( House_Style_Dismissals::record( 14 ) );
		House_Style_Dismissals::record( 11 );
		House_Style_Dismissals::record( 12 );
		$this->assertNull( House_Style_Dismissals::record( 13 ) );
	}

	/**
	 * Restoring a note takes its dismissal back.
	 */
	public function test_forget_takes_back_dismissal(): void {
		$this->give_kind( 'passive voice', 11, 12, 13 );
		House_Style_Dismissals::record( 11 );
		House_Style_Dismissals::record( 12 );

		$this->assertSame( 'passive voice', House_Style_Dismissals::forget( 12 ) );
		$this->assertNull( House_Style_Dismissals::record( 13 ) );
	}

	/**
	 * After the offer is saved or skipped, the count starts again.
	 */
	public function test_reset_starts_count_again(): void {
		$this->give_kind( 'passive voice', 11, 12, 13, 14 );
		House_Style_Dismissals::record( 11 );
		House_Style_Dismissals::record( 12 );
		House_Style_Dismissals::record( 13 );

		House_Style_Dismissals::reset( 'Passive voice' );

		$this->assertNull( House_Style_Dismissals::record( 14 ) );
		$this->assertNull( House_Style_Dismissals::get_offer( 'passive voice' ) );
	}

	/**
	 * No offer when the user's reviews already follow the rule.
	 */
	public function test_no_offer_when_rule_exists(): void {
		House_Style::add_rule( House_Style::SCOPE_USER, "Don't flag passive voice" );
		$this->give_kind( 'passive voice', 11, 12, 13 );

		House_Style_Dismissals::record( 11 );
		House_Style_Dismissals::record( 12 );
		$this->assertNull( House_Style_Dismissals::record( 13 ) );
	}

	/**
	 * Counts belong to one user.
	 */
	public function test_counts_are_per_user(): void {
		$this->give_kind( 'passive voice', 11, 12, 13 );
		House_Style_Dismissals::record( 11, 8 );
		House_Style_Dismissals::record( 12, 8 );

		$this->assertNull( House_Style_Dismissals::record( 13 ) );
		$this->assertNotNull( House_Style_Dismissals::record( 13, 8 ) );
	}

	/**
	 * Counts belong to one site, under a site-prefixed key.
	 */
	public function test_counts_are_per_site(): void {
		$this->give_kind( 'passive voice', 11, 12, 13 );
		House_Style_Dismissals::record( 11 );
		House_Style_Dismissals::record( 12 );

		$GLOBALS['test_blog_id'] = 2;
		$this->assertNull( House_Style_Dismissals::record( 13 ) );
		$this->assertArrayHasKey( 'wp_2_' . House_Style_Dismissals::USER_META_KEY, $GLOBALS['test_user_meta'][ self::USER_ID ] );
		$this->assertArrayHasKey( 'wp_' . House_Style_Dismissals::USER_META_KEY, $GLOBALS['test_user_meta'][ self::USER_ID ] );
	}

	/**
	 * The threshold can be changed, within limits.
	 */
	public function test_threshold_filter(): void {
		$GLOBALS['test_filter_results'] = array( 'ai_feedback_dismissal_rule_threshold' => 2 );
		$this->give_kind( 'passive voice', 11, 12 );
		House_Style_Dismissals::record( 11 );
		$this->assertNotNull( House_Style_Dismissals::record( 12 ) );

		$GLOBALS['test_filter_results'] = array( 'ai_feedback_dismissal_rule_threshold' => 1 );
		$this->assertSame( 2, House_Style_Dismissals::get_threshold() );
		$GLOBALS['test_filter_results'] = array( 'ai_feedback_dismissal_rule_threshold' => 'lots' );
		$this->assertSame( House_Style_Dismissals::DEFAULT_THRESHOLD, House_Style_Dismissals::get_threshold() );
		$GLOBALS['test_filter_results'] = array( 'ai_feedback_dismissal_rule_threshold' => 99 );
		$this->assertSame( 10, House_Style_Dismissals::get_threshold() );
	}

	/**
	 * The proposed rule is valid house style text, and stays under the rule length cap.
	 */
	public function test_proposed_rule_fits(): void {
		$kind = str_repeat( 'a', House_Style_Dismissals::MAX_KIND_LENGTH );
		$text = House_Style_Dismissals::proposed_rule( $kind );
		$this->assertSame( "Don't flag " . $kind . '.', $text );
		$this->assertFalse( House_Style::is_too_long( $text ) );
	}

	/**
	 * The number of kinds is capped, dropping the least recently dismissed.
	 */
	public function test_kinds_capped(): void {
		for ( $i = 1; $i <= House_Style_Dismissals::MAX_KINDS + 5; $i++ ) {
			$this->give_kind( 'kind ' . $i, 100 + $i );
			House_Style_Dismissals::record( 100 + $i );
		}

		$stored = $GLOBALS['test_user_meta'][ self::USER_ID ][ House_Style_Dismissals::user_meta_key() ];
		$this->assertCount( House_Style_Dismissals::MAX_KINDS, $stored );
		$this->assertSame( 'kind 6', $stored[0]['kind'] );
	}

	/**
	 * Notes kept per kind are capped.
	 */
	public function test_notes_per_kind_capped(): void {
		for ( $i = 1; $i <= House_Style_Dismissals::MAX_NOTES_PER_KIND + 3; $i++ ) {
			$this->give_kind( 'passive voice', $i );
			House_Style_Dismissals::record( $i );
		}

		$stored = $GLOBALS['test_user_meta'][ self::USER_ID ][ House_Style_Dismissals::user_meta_key() ];
		$this->assertCount( House_Style_Dismissals::MAX_NOTES_PER_KIND, $stored[0]['notes'] );
	}

	/**
	 * Malformed stored values are dropped.
	 */
	public function test_malformed_storage_ignored(): void {
		$GLOBALS['test_user_meta'][ self::USER_ID ][ House_Style_Dismissals::user_meta_key() ] = array(
			'not an entry',
			array( 'kind' => '' ),
			array(
				'kind'  => 'passive voice',
				'notes' => array( 'x', -1, 11, 11, 12 ),
			),
		);
		$this->give_kind( 'passive voice', 13 );

		$this->assertNotNull( House_Style_Dismissals::record( 13 ) );
		$this->assertSame( array( 'passive voice' ), House_Style_Dismissals::get_prompt_kinds( self::USER_ID ) );
	}

	/**
	 * Prompt kinds are the dismissed kinds, most recent first.
	 */
	public function test_prompt_kinds_most_recent_first(): void {
		$this->give_kind( 'passive voice', 11 );
		$this->give_kind( 'Oxford comma', 12 );
		$this->give_kind( 'jargon', 13 );
		House_Style_Dismissals::record( 11 );
		House_Style_Dismissals::record( 12 );
		House_Style_Dismissals::record( 13 );
		House_Style_Dismissals::record( 11 );
		House_Style_Dismissals::forget( 13 );

		$this->assertSame( array( 'passive voice', 'Oxford comma' ), House_Style_Dismissals::get_prompt_kinds( self::USER_ID ) );
		$this->assertSame( array(), House_Style_Dismissals::get_prompt_kinds( 0 ) );
	}

	/**
	 * Backslashes survive saving.
	 */
	public function test_backslashes_kept(): void {
		$this->give_kind( 'C:\\paths', 11 );
		House_Style_Dismissals::record( 11 );
		$this->assertSame( array( 'C:\\paths' ), House_Style_Dismissals::get_prompt_kinds( self::USER_ID ) );
	}

	/**
	 * The privacy tools export and erase counts on every site.
	 */
	public function test_export_and_erase(): void {
		$GLOBALS['test_user_emails'] = array( 'a@example.test' => self::USER_ID );
		$this->give_kind( 'passive voice', 11 );
		House_Style_Dismissals::record( 11 );
		$GLOBALS['test_blog_id'] = 3;
		House_Style_Dismissals::record( 11 );

		$export = House_Style_Dismissals::export_personal_data( 'a@example.test' );
		$this->assertCount( 2, $export['data'] );
		$this->assertSame( 'passive voice', $export['data'][0]['data'][0]['value'] );

		$erased = House_Style_Dismissals::erase_personal_data( 'a@example.test' );
		$this->assertTrue( $erased['items_removed'] );
		$this->assertSame( array(), $GLOBALS['test_user_meta'][ self::USER_ID ] );
	}
}
