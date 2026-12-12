<?php
/**
 * Tests for strength notes left by Review_Service::review_document().
 *
 * Runs in separate processes because each test defines AI_FEEDBACK_MOCK_MODE.
 *
 * @package AI_Feedback\Tests
 */

namespace AI_Feedback\Tests;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use AI_Feedback\Review_History;
use AI_Feedback\Review_Progress;
use AI_Feedback\Review_Service;
use AI_Feedback\Strength_Notes;

/**
 * Strength note tests with the mock AI response and the fake comment API.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class StrengthNotesTest extends TestCase {

	/**
	 * Post under review.
	 *
	 * @var int
	 */
	private const POST_ID = 10;

	/**
	 * Use mock mode, a clean fake comment store and strength notes turned on.
	 */
	protected function setUp(): void {
		parent::setUp();

		require_once __DIR__ . '/fixtures/fake-comments.php';
		require_once dirname( __DIR__, 2 ) . '/includes/class-plugin.php';

		if ( ! defined( 'AI_FEEDBACK_MOCK_MODE' ) ) {
			define( 'AI_FEEDBACK_MOCK_MODE', true );
		}

		\ai_feedback_test_reset_comments(); // @phpstan-ignore function.notFound (defined in the fixture above)
		$GLOBALS['test_post_meta']        = array();
		$GLOBALS['test_current_user_can'] = true;
		$GLOBALS['test_user_meta']        = array(
			1 => array( Strength_Notes::PREFERENCE => '1' ),
		);
	}

	/**
	 * Blocks under review.
	 *
	 * @param  array<string, int|list<int>> $note_ids Note thread each block links, by client ID.
	 * @return list<array<string, mixed>>
	 */
	private function blocks( array $note_ids = array() ): array {
		$blocks = array();
		foreach ( array( 'block-1', 'block-2', 'block-3' ) as $index => $client_id ) {
			$block = array(
				'clientId' => $client_id,
				'name'     => 'core/paragraph',
				'content'  => 'Paragraph ' . ( $index + 1 ) . ' says something worth reading.',
			);
			if ( isset( $note_ids[ $client_id ] ) ) {
				$block['note_id'] = $note_ids[ $client_id ];
			}
			$blocks[] = $block;
		}

		return $blocks;
	}

	/**
	 * Have the mock AI return this response.
	 *
	 * @param list<array<string, mixed>> $feedback  Feedback items.
	 * @param list<string>               $praised   Client IDs of the blocks with a strength.
	 */
	private function mock_response( array $feedback, array $praised ): void {
		$strengths = array();
		foreach ( $praised as $block_id ) {
			$strengths[] = array(
				'block_id' => $block_id,
				'text'     => 'What ' . $block_id . ' says is clear.',
			);
		}

		$GLOBALS['test_filter_results'] = array(
			'ai_feedback_mock_review' => array(
				'summary'   => 'A solid draft.',
				'feedback'  => $feedback,
				'strengths' => $strengths,
			),
		);
	}

	/**
	 * A feedback item for a block.
	 *
	 * @param  string $block_id Block ID.
	 * @return array<string, mixed>
	 */
	private function item( string $block_id ): array {
		return array(
			'block_id' => $block_id,
			'category' => 'content',
			'severity' => 'important',
			'title'    => 'Revisit ' . $block_id,
			'feedback' => 'Something about ' . $block_id . ' could be clearer.',
		);
	}

	/**
	 * Run a review.
	 *
	 * @param  array<string, mixed> $options Options over the defaults.
	 * @return array<string, mixed>
	 */
	private function review( array $options = array() ): array {
		$result = ( new Review_Service() )->review_document(
			self::POST_ID,
			$options + array(
				'post_title' => 'Draft',
				'blocks'     => $this->blocks(),
			)
		);
		$this->assertIsArray( $result );

		$review = array();
		foreach ( $result as $key => $value ) {
			$review[ (string) $key ] = $value;
		}

		return $review;
	}

	/**
	 * The strength notes a review left, by client ID.
	 *
	 * @param  array<string, mixed> $review Review result.
	 * @return array<string, int>
	 */
	private function strength_notes( array $review ): array {
		$this->assertIsArray( $review['strength_notes'] );
		$notes = array();
		foreach ( $review['strength_notes'] as $client_id => $note_id ) {
			$this->assertIsInt( $note_id );
			$notes[ (string) $client_id ] = $note_id;
		}

		return $notes;
	}

	/**
	 * Strength notes are off unless the user turns them on.
	 */
	public function test_off_by_default(): void {
		$GLOBALS['test_user_meta'] = array();
		$this->mock_response( array( $this->item( 'block-2' ) ), array( 'block-1' ) );

		$review = $this->review();

		$this->assertFalse( Strength_Notes::is_enabled() );
		$this->assertSame( array(), $review['strength_notes'] );
		$this->assertIsArray( $review['strengths'] );
		$this->assertCount( 1, $review['strengths'] );
		$this->assertIsArray( $GLOBALS['test_comments'] );
		$this->assertCount( 1, $GLOBALS['test_comments'] );
	}

	/**
	 * A strength becomes a note on its block, marked as a strength and
	 * never as feedback, and stays out of the review's notes and counts.
	 */
	public function test_leaves_strength_note_outside_the_counts(): void {
		$this->mock_response( array( $this->item( 'block-2' ) ), array( 'block-1' ) );

		$review = $this->review();

		$strengths = $this->strength_notes( $review );
		$this->assertSame( array( 'block-1' ), array_keys( $strengths ) );
		$note_id = $strengths['block-1'];

		$note = get_comment( $note_id );
		$this->assertInstanceOf( \WP_Comment::class, $note );
		$this->assertSame( 'note', $note->comment_type );
		$this->assertSame( '0', $note->comment_parent );
		$this->assertSame( '0', $note->comment_approved );
		$this->assertSame( 'What block-1 says is clear.', $note->comment_content );
		$this->assertTrue( Strength_Notes::is_strength_note( $note_id ) );
		$this->assertSame( '', get_comment_meta( $note_id, 'ai_feedback', true ) );
		$this->assertSame( '', get_comment_meta( $note_id, 'review_id', true ) );
		$this->assertSame( $review['review_id'], get_comment_meta( $note_id, Strength_Notes::REVIEW_META_KEY, true ) );
		$this->assertSame( 'block-1', get_comment_meta( $note_id, 'block_id', true ) );

		$this->assertSame( 1, $review['note_count'] );
		$this->assertIsArray( $review['note_ids'] );
		$this->assertNotContains( $note_id, $review['note_ids'] );
		$this->assertIsArray( $review['notes'] );
		$this->assertNotContains( $note_id, array_column( $review['notes'], 'id' ) );
		$this->assertIsArray( $review['block_mapping'] );
		$this->assertNotContains( $note_id, $review['block_mapping'] );
		$this->assertIsString( $review['review_id'] );
		$this->assertNotContains( $note_id, Review_Progress::get_review_note_ids( self::POST_ID, $review['review_id'] ) );
	}

	/**
	 * A block with feedback in this review, or a note thread already, gets
	 * no strength note.
	 */
	public function test_skips_blocks_with_a_thread(): void {
		$this->mock_response( array( $this->item( 'block-2' ) ), array( 'block-1', 'block-2', 'block-3' ) );

		$thread = wp_insert_comment(
			array(
				'comment_post_ID' => self::POST_ID,
				'comment_type'    => 'note',
				'comment_content' => 'An editor note.',
			)
		);
		$this->assertIsInt( $thread );

		$review = $this->review( array( 'blocks' => $this->blocks( array( 'block-3' => $thread ) ) ) );

		$this->assertSame( array( 'block-1' ), array_keys( $this->strength_notes( $review ) ) );
	}

	/**
	 * A link to a note that no longer exists does not block a strength note.
	 */
	public function test_ignores_links_to_missing_notes(): void {
		$this->mock_response( array(), array( 'block-3' ) );

		$review = $this->review( array( 'blocks' => $this->blocks( array( 'block-3' => 99999 ) ) ) );

		$this->assertSame( array( 'block-3' ), array_keys( $this->strength_notes( $review ) ) );
	}

	/**
	 * The next review removes earlier strength notes, says which, and may
	 * leave new ones, even on the same block.
	 */
	public function test_next_review_replaces_strength_notes(): void {
		$this->mock_response( array(), array( 'block-1', 'block-3' ) );
		$first     = $this->strength_notes( $this->review() );
		$old_links = array(
			'block-1' => $first['block-1'],
			'block-3' => $first['block-3'],
		);

		$this->mock_response( array(), array( 'block-1' ) );
		$second = $this->review( array( 'blocks' => $this->blocks( $old_links ) ) );

		$this->assertSame( array_values( $first ), $second['removed_strength_notes'] );
		$this->assertNull( get_comment( $first['block-1'] ) );
		$this->assertNull( get_comment( $first['block-3'] ) );
		$new = $this->strength_notes( $second );
		$this->assertSame( array( 'block-1' ), array_keys( $new ) );
		$this->assertNotSame( $first['block-1'], $new['block-1'] );
	}

	/**
	 * The next review removes earlier strength notes even when strength
	 * notes were turned off since.
	 */
	public function test_removes_strength_notes_once_turned_off(): void {
		$this->mock_response( array(), array( 'block-1' ) );
		$first = $this->strength_notes( $this->review() );

		$GLOBALS['test_user_meta'] = array();
		$second                    = $this->review();

		$this->assertSame( array( $first['block-1'] ), $second['removed_strength_notes'] );
		$this->assertSame( array(), $second['strength_notes'] );
	}

	/**
	 * When the feedback notes cannot be saved, the earlier strength notes
	 * stay and none are reported removed.
	 */
	public function test_keeps_strength_notes_when_feedback_notes_fail(): void {
		$this->mock_response( array(), array( 'block-1' ) );
		$first = $this->strength_notes( $this->review() );

		$this->mock_response( array( $this->item( 'block-2' ) ), array( 'block-3' ) );
		$GLOBALS['test_comment_insert_fails'] = true;
		$second                               = $this->review();

		$this->assertArrayHasKey( 'notes_error', $second );
		$this->assertSame( array(), $second['removed_strength_notes'] );
		$this->assertSame( array(), $second['strength_notes'] );
		$this->assertInstanceOf( \WP_Comment::class, get_comment( $first['block-1'] ) );
	}

	/**
	 * After reinstall the strength note remains discoverable through its
	 * comment meta, even with the preference off and no post marker.
	 */
	public function test_removes_retained_strength_notes_without_a_post_marker(): void {
		$this->mock_response( array(), array( 'block-1' ) );
		$note_id = $this->strength_notes( $this->review() )['block-1'];

		$GLOBALS['test_post_meta'] = array();
		$GLOBALS['test_user_meta'] = array();

		$second = $this->review();
		$this->assertSame( array( $note_id ), $second['removed_strength_notes'] );
		$this->assertSame( array(), $second['strength_notes'] );
		$this->assertNull( get_comment( $note_id ) );
	}

	public function test_keeps_a_note_when_a_reply_lands_after_the_batch_scan(): void {
		$this->mock_response( array(), array( 'block-1' ) );
		$note_id  = $this->strength_notes( $this->review() )['block-1'];
		$reply_id = 0;

		$GLOBALS['test_strength_note_lock'] = static function () use ( $note_id, &$reply_id ): string {
			$reply_id = (int) wp_insert_comment(
				array(
					'comment_post_ID' => self::POST_ID,
					'comment_type'    => 'note',
					'comment_parent'  => $note_id,
					'comment_content' => 'Let’s discuss this.',
				)
			);
			return '1';
		};

		try {
			$this->assertSame( array(), ( new Strength_Notes() )->remove_previous( self::POST_ID, 'next-review' ) );
		} finally {
			unset( $GLOBALS['test_strength_note_lock'] );
		}
		$this->assertInstanceOf( \WP_Comment::class, get_comment( $note_id ) );
		$reply = get_comment( $reply_id );
		$this->assertInstanceOf( \WP_Comment::class, $reply );
		$this->assertSame( (string) $note_id, $reply->comment_parent );
	}

	/**
	 * A strength note someone replied to is a conversation, so it stays.
	 */
	public function test_keeps_strength_note_with_replies(): void {
		$this->mock_response( array(), array( 'block-1' ) );
		$first   = $this->strength_notes( $this->review() );
		$note_id = $first['block-1'];
		wp_insert_comment(
			array(
				'comment_post_ID' => self::POST_ID,
				'comment_type'    => 'note',
				'comment_parent'  => $note_id,
				'comment_content' => 'Thanks!',
			)
		);

		$second = $this->review( array( 'blocks' => $this->blocks( array( 'block-1' => array( 9999, $note_id ) ) ) ) );

		$this->assertSame( array(), $second['removed_strength_notes'] );
		$this->assertInstanceOf( \WP_Comment::class, get_comment( $note_id ) );
		// The block still links that thread, so it gets no second one.
		$this->assertSame( array(), $second['strength_notes'] );
	}

	/**
	 * Of several strength notes, only those nobody replied to go.
	 */
	public function test_removes_only_unanswered_strength_notes(): void {
		$this->mock_response( array(), array( 'block-1', 'block-3' ) );
		$first = $this->strength_notes( $this->review() );
		foreach ( array( 'block-1' => '', 'block-3' => 'Thanks!' ) as $block_id => $content ) {
			wp_insert_comment(
				array(
					'comment_post_ID' => self::POST_ID,
					'comment_type'    => 'note',
					'comment_parent'  => $first[ $block_id ],
					'comment_content' => $content,
					'comment_meta'    => array( '_wp_note_status' => 'resolved' ),
				)
			);
		}

		$this->mock_response( array(), array() );
		$second = $this->review();

		$this->assertSame( array( $first['block-1'] ), $second['removed_strength_notes'] );
		$this->assertNull( get_comment( $first['block-1'] ) );
		$this->assertInstanceOf( \WP_Comment::class, get_comment( $first['block-3'] ) );
	}

	/**
	 * Later chunks of one review keep the strength notes earlier chunks left.
	 */
	public function test_later_chunk_keeps_this_reviews_strength_notes(): void {
		$this->mock_response( array(), array( 'block-1' ) );
		$first = $this->review( array( 'review_id' => 'chunked' ) );

		$this->mock_response( array(), array( 'block-3' ) );
		$second = $this->review( array( 'review_id' => 'chunked' ) );

		$this->assertSame( array(), $second['removed_strength_notes'] );
		$this->assertInstanceOf( \WP_Comment::class, get_comment( $this->strength_notes( $first )['block-1'] ) );
		$this->assertSame( array( 'block-3' ), array_keys( $this->strength_notes( $second ) ) );
	}

	/**
	 * A later chunk, sent with links an earlier chunk's removal made stale,
	 * still replaces the strength note on its block.
	 */
	public function test_later_chunk_replaces_strength_note_an_earlier_chunk_removed(): void {
		$this->mock_response( array(), array( 'block-3' ) );
		$old       = $this->strength_notes( $this->review() );
		$old_links = $this->blocks( array( 'block-3' => $old['block-3'] ) );

		// Part 0 covers the first two blocks and removes the old note.
		$this->mock_response( array(), array() );
		$part_0 = $this->review(
			array(
				'review_id' => 'chunked',
				'blocks'    => array_slice( $old_links, 0, 2 ),
			)
		);
		$this->assertSame( array( $old['block-3'] ), $part_0['removed_strength_notes'] );

		// Part 1 was built before part 0 ran, so it still links the old note.
		$this->mock_response( array(), array( 'block-3' ) );
		$part_1 = $this->review(
			array(
				'review_id' => 'chunked',
				'blocks'    => array_slice( $old_links, 2 ),
			)
		);

		$new = $this->strength_notes( $part_1 );
		$this->assertSame( array( 'block-3' ), array_keys( $new ) );
		$this->assertNotSame( $old['block-3'], $new['block-3'] );
	}

	/**
	 * Follow-up feedback on a praised block starts its own thread rather
	 * than a reply under the praise.
	 */
	public function test_follow_up_feedback_never_joins_a_strength_thread(): void {
		$this->mock_response( array( $this->item( 'block-2' ) ), array( 'block-1' ) );
		$first = $this->review();
		$this->assertIsArray( $first['block_mapping'] );
		$open     = $first['block_mapping']['block-2'];
		$strength = $this->strength_notes( $first )['block-1'];

		$this->mock_response( array( $this->item( 'block-1' ) ), array() );
		$second = $this->review( array( 'existing_feedback' => array( array( 'id' => $open ) ) ) );

		$this->assertIsArray( $second['block_mapping'] );
		$thread = $second['block_mapping']['block-1'];
		$this->assertIsInt( $thread );
		$this->assertNotSame( $strength, $thread );
		$note = get_comment( $thread );
		$this->assertInstanceOf( \WP_Comment::class, $note );
		$this->assertSame( '0', $note->comment_parent );
		$this->assertSame( '1', get_comment_meta( $thread, 'ai_feedback', true ) );
	}

	/**
	 * A strength note never counts toward the next review's comparison,
	 * whether resolved or left open.
	 */
	public function test_strength_notes_stay_out_of_the_comparison(): void {
		$this->mock_response( array( $this->item( 'block-2' ) ), array( 'block-1', 'block-3' ) );
		$first     = $this->review();
		$strengths = $this->strength_notes( $first );
		Review_History::record( self::POST_ID, $first );
		wp_set_comment_status( $strengths['block-1'], 'approve' );

		$this->assertIsArray( $first['note_ids'] );
		$compared = Review_Progress::compare(
			self::POST_ID,
			array( 'open_note_ids' => array_merge( $first['note_ids'], array_values( $strengths ) ) )
		);

		$this->assertSame( 0, $compared['addressed'] );
		$this->assertSame( 1, $compared['still_open'] );
		$this->assertSame( $first['note_ids'], $compared['open_ids'] );
	}
}
