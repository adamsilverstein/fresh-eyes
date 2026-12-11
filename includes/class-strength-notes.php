<?php
/**
 * Strength Notes
 *
 * Leaves a review's strengths as notes on their blocks, when the user
 * turns that on.
 *
 * @package AI_Feedback
 */

namespace AI_Feedback;

/**
 * Strength Notes class.
 *
 * A strength note says what a block does well, so there is nothing to act
 * on. It is marked with its own meta and never with `ai_feedback` or
 * `review_id`, so every query for feedback notes - progress, totals,
 * exports, history, threading and the notes sent back to the AI - leaves it
 * out. The next review removes it and may leave new ones.
 */
class Strength_Notes {

	/**
	 * Comment meta marking a strength note.
	 *
	 * @var string
	 */
	public const META_KEY = 'ai_feedback_strength';

	/**
	 * Comment meta holding the review a strength note came from.
	 *
	 * @var string
	 */
	public const REVIEW_META_KEY = 'ai_feedback_strength_review';

	/**
	 * Post meta set once a post has had strength notes, so reviews of other
	 * posts skip looking for them. It is never cleared: a concurrent review
	 * could add notes just after another found none left.
	 *
	 * @var string
	 */
	public const POST_META_KEY = '_ai_feedback_strength_notes';

	/**
	 * User preference, and site option, for leaving strength notes.
	 *
	 * @var string
	 */
	public const PREFERENCE = 'ai_feedback_strength_notes';

	/**
	 * Register the meta that marks strength notes, so nobody can set it
	 * through the API.
	 */
	public static function register_meta(): void {
		register_meta(
			'comment',
			self::META_KEY,
			array(
				'type'          => 'string',
				'single'        => true,
				'description'   => __( 'Marks a strength note written by Fresh Eyes.', 'fresh-eyes' ),
				'show_in_rest'  => false,
				'auth_callback' => '__return_false',
			)
		);
	}

	/**
	 * Whether a user leaves strengths as notes. Off unless turned on.
	 *
	 * @param  int|null $user_id User ID. Defaults to the current user.
	 * @return bool
	 */
	public static function is_enabled( ?int $user_id = null ): bool {
		$value = User_Preferences::get( self::PREFERENCE, false, $user_id );

		// Stored meta can be any type, such as an array; only a scalar counts.
		return ( is_bool( $value ) || is_int( $value ) || is_string( $value ) ) && rest_sanitize_boolean( $value );
	}

	/**
	 * Whether a note is a strength note.
	 *
	 * @param  int $note_id Note ID.
	 * @return bool
	 */
	public static function is_strength_note( int $note_id ): bool {
		return '1' === get_comment_meta( $note_id, self::META_KEY, true );
	}

	/**
	 * Remove the strength notes earlier reviews left on a post.
	 *
	 * Notes from this review, from an earlier chunk, are kept. So is a note
	 * someone replied to, since it is a conversation now.
	 *
	 * @param  int    $post_id   Post ID.
	 * @param  string $review_id Current review ID.
	 * @return list<int> IDs of the removed notes.
	 */
	public function remove_previous( int $post_id, string $review_id ): array {
		if ( '1' !== get_post_meta( $post_id, self::POST_META_KEY, true ) ) {
			return array();
		}

		$notes = get_comments(
			array(
				'post_id'    => $post_id,
				'type'       => 'note',
				'status'     => 'any',
				'parent'     => 0,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query' => array(
					array(
						'key'   => self::META_KEY,
						'value' => '1',
					),
				),
			)
		);

		$candidates = array();
		foreach ( $notes as $note ) {
			$note_id = (int) $note->comment_ID;
			if ( (int) $note->comment_post_ID !== $post_id || ! self::is_strength_note( $note_id ) ) {
				continue;
			}
			if ( '' === $review_id || get_comment_meta( $note_id, self::REVIEW_META_KEY, true ) !== $review_id ) {
				$candidates[] = $note_id;
			}
		}

		$answered = $this->get_answered( $post_id, $candidates );
		$removed  = array();
		foreach ( $candidates as $note_id ) {
			if ( ! isset( $answered[ $note_id ] ) && wp_delete_comment( $note_id, true ) ) {
				$removed[] = $note_id;
			}
		}

		return $removed;
	}

	/**
	 * Leave each strength as a note on its block.
	 *
	 * A block that already has a note thread, or gets feedback in this
	 * review, is skipped: a block links one thread, and praise should not
	 * replace or sit inside a thread about something to fix. The strength
	 * still shows in the sidebar.
	 *
	 * @param  array<mixed>         $strengths      Parsed strengths.
	 * @param  int                  $post_id        Post ID.
	 * @param  array<mixed>         $blocks         Blocks sent for review.
	 * @param  array<mixed>         $feedback_items Feedback items of this review.
	 * @param  array<string, mixed> $review_data    Review ID, model, timestamp and persona.
	 * @param  int[]                $removed        Strength notes just removed, whose links no longer count.
	 * @return array<string, int> Map of block client ID to strength note ID.
	 */
	public function create( array $strengths, int $post_id, array $blocks, array $feedback_items, array $review_data, array $removed = array() ): array {
		$busy = self::get_feedback_block_ids( $feedback_items );
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) || ! is_string( $block['clientId'] ?? null ) ) {
				continue;
			}
			$linked = $block['note_id'] ?? null;
			if ( is_numeric( $linked ) && (int) $linked > 0 && ! in_array( (int) $linked, $removed, true ) ) {
				$busy[ $block['clientId'] ] = true;
			}
		}

		$review_id     = is_string( $review_data['review_id'] ?? null ) ? $review_data['review_id'] : '';
		$notes_manager = new Notes_Manager();
		$mapping       = array();
		foreach ( $strengths as $strength ) {
			if ( ! is_array( $strength ) ) {
				continue;
			}
			$block_id = is_string( $strength['block_id'] ?? null ) ? $strength['block_id'] : '';
			$text     = Response_Parser::sanitize_strength_text( $strength['text'] ?? null );
			if ( '' === $block_id || '' === $text || isset( $busy[ $block_id ] ) || isset( $mapping[ $block_id ] ) ) {
				continue;
			}
			// A thread an earlier review left on the block this session.
			if ( null !== $notes_manager->get_existing_note_for_block( $post_id, $block_id ) ) {
				continue;
			}

			$meta = array(
				self::META_KEY        => '1',
				self::REVIEW_META_KEY => $review_id,
				'block_id'            => $block_id,
			);
			foreach ( array( 'block_name', 'block_anchor' ) as $key ) {
				if ( is_string( $strength[ $key ] ?? null ) && '' !== $strength[ $key ] ) {
					$meta[ $key ] = $strength[ $key ];
				}
			}
			if ( is_string( $review_data['model'] ?? null ) && '' !== $review_data['model'] ) {
				$meta['ai_model'] = $review_data['model'];
			}
			if ( is_string( $review_data['timestamp'] ?? null ) && '' !== $review_data['timestamp'] ) {
				$meta['created_at'] = $review_data['timestamp'];
			}

			// wp_insert_comment() unslashes the fields and each meta value.
			$note_id = wp_insert_comment(
				wp_slash(
					array(
						'comment_post_ID'  => $post_id,
						'comment_type'     => 'note',
						'comment_content'  => $text,
						'comment_approved' => '0',
						'comment_parent'   => 0,
						'user_id'          => Fresh_Eyes_User::author_id(),
						'comment_author'   => Plugin::get_ai_feedback_author(),
						'comment_meta'     => $meta,
					)
				)
			);

			if ( ! $note_id ) {
				Logger::debug( sprintf( 'Could not leave a strength note on block %s', $block_id ) );
				continue;
			}

			$mapping[ $block_id ] = (int) $note_id;
		}

		if ( array() !== $mapping ) {
			update_post_meta( $post_id, self::POST_META_KEY, '1' );
		}

		return $mapping;
	}

	/**
	 * Client IDs of the blocks a review's feedback is about.
	 *
	 * @param  array<mixed> $feedback_items Feedback items.
	 * @return array<string, true> Client IDs as keys.
	 */
	private static function get_feedback_block_ids( array $feedback_items ): array {
		$ids = array();
		foreach ( $feedback_items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			if ( is_string( $item['block_id'] ?? null ) && '' !== $item['block_id'] ) {
				$ids[ $item['block_id'] ] = true;
			}
			foreach ( is_array( $item['block_ids'] ?? null ) ? $item['block_ids'] : array() as $block_id ) {
				if ( is_string( $block_id ) && '' !== $block_id ) {
					$ids[ $block_id ] = true;
				}
			}
		}

		return $ids;
	}

	/**
	 * The notes, of those given, that someone replied to.
	 *
	 * @param  int   $post_id  Post ID.
	 * @param  int[] $note_ids Note IDs.
	 * @return array<int, true> Note IDs as keys.
	 */
	private function get_answered( int $post_id, array $note_ids ): array {
		if ( array() === $note_ids ) {
			return array();
		}

		$replies = get_comments(
			array(
				'post_id'    => $post_id,
				'type'       => 'note',
				'status'     => 'any',
				'parent__in' => $note_ids,
			)
		);

		$answered = array();
		foreach ( $replies as $reply ) {
			$answered[ (int) $reply->comment_parent ] = true;
		}

		return $answered;
	}
}
