<?php
/**
 * Dismissals that lead to a house style offer
 *
 * @package AI_Feedback
 */

namespace AI_Feedback;

/**
 * Counts a user's dismissals of each kind of note, and offers to stop
 * flagging a kind once it has been dismissed often enough.
 *
 * Each review note carries a short name for what it flags (its kind, such
 * as "passive voice"), written by the AI as part of the review. Only the
 * sidebar's Dismiss counts: a note resolved by applying its fix is not a
 * dismissal. Counts are per user and per site, like personal house style
 * rules, and cover every post. Nothing is saved to house style here; the
 * offer is a proposed rule the user saves or skips.
 */
class House_Style_Dismissals {

	/**
	 * Comment meta holding a note's kind.
	 */
	public const NOTE_META_KEY = 'feedback_kind';

	/**
	 * User meta holding a user's dismissals, after the site's table prefix.
	 * See user_meta_key().
	 */
	public const USER_META_KEY = 'ai_feedback_dismissed_kinds';

	/**
	 * Most characters in a kind. Short enough that the proposed rule always
	 * fits House_Style::MAX_RULE_LENGTH.
	 */
	public const MAX_KIND_LENGTH = 60;

	/**
	 * Most kinds kept per user. The least recently dismissed go first.
	 */
	public const MAX_KINDS = 50;

	/**
	 * Most note IDs kept per kind.
	 */
	public const MAX_NOTES_PER_KIND = 10;

	/**
	 * Dismissals of one kind before the offer, by default.
	 */
	public const DEFAULT_THRESHOLD = 3;

	/**
	 * Most kinds listed in a review prompt.
	 */
	public const MAX_PROMPT_KINDS = 10;

	/**
	 * Most tries at saving dismissals while other requests save them too.
	 */
	private const MAX_SAVE_ATTEMPTS = 3;

	/**
	 * Make a kind single-line plain text, like a house style rule.
	 *
	 * @param  mixed $kind Kind.
	 * @return string Clean kind, or an empty string when nothing usable is left.
	 */
	public static function sanitize_kind( mixed $kind ): string {
		$kind = House_Style::sanitize_rule( $kind );
		// A double quote would close the quoting in the prompt and the rule.
		$kind = trim( str_replace( '"', "'", $kind ), " .!?;:,\t" );
		return mb_strlen( $kind ) > self::MAX_KIND_LENGTH ? '' : $kind;
	}

	/**
	 * Get a note's kind.
	 *
	 * @param  int $note_id Note ID.
	 * @return string Kind, or an empty string when the note has none.
	 */
	public static function get_note_kind( int $note_id ): string {
		return $note_id > 0 ? self::sanitize_kind( get_comment_meta( $note_id, self::NOTE_META_KEY, true ) ) : '';
	}

	/**
	 * Record that a user dismissed a note.
	 *
	 * @param  int $note_id Note ID.
	 * @param  int $user_id User. Defaults to the current user.
	 * @return array{kind: string, text: string, count: int}|null Offer to stop flagging the note's kind, or null.
	 */
	public static function record( int $note_id, int $user_id = 0 ): ?array {
		$user_id = $user_id > 0 ? $user_id : get_current_user_id();
		$kind    = self::get_note_kind( $note_id );
		if ( $user_id <= 0 || '' === $kind ) {
			return null;
		}

		$key = self::key( $kind );
		self::update(
			$user_id,
			static function ( array $entries ) use ( $key, $kind, $note_id ): array {
				$notes   = $entries[ $key ]['notes'] ?? array();
				$notes   = array_values( array_diff( $notes, array( $note_id ) ) );
				$notes[] = $note_id;

				// Kept newest last, so the oldest go when a list is full.
				unset( $entries[ $key ] );
				$entries[ $key ] = array(
					'kind'  => $kind,
					'notes' => array_slice( $notes, -self::MAX_NOTES_PER_KIND ),
					'time'  => time(),
				);
				return $entries;
			}
		);

		return self::get_offer( $kind, $user_id );
	}

	/**
	 * Take back a dismissal, as when the note is restored.
	 *
	 * @param  int $note_id Note ID.
	 * @param  int $user_id User. Defaults to the current user.
	 * @return string The note's kind, or an empty string when it has none.
	 */
	public static function forget( int $note_id, int $user_id = 0 ): string {
		$user_id = $user_id > 0 ? $user_id : get_current_user_id();
		$kind    = self::get_note_kind( $note_id );
		if ( $user_id <= 0 || '' === $kind ) {
			return $kind;
		}

		$key = self::key( $kind );
		self::update(
			$user_id,
			static function ( array $entries ) use ( $key, $note_id ): array {
				if ( isset( $entries[ $key ] ) ) {
					$entries[ $key ]['notes'] = array_values( array_diff( $entries[ $key ]['notes'], array( $note_id ) ) );
				}
				return $entries;
			}
		);

		return $kind;
	}

	/**
	 * Start counting a kind again, after the user saved or skipped its offer.
	 *
	 * @param  mixed $kind    Kind.
	 * @param  int   $user_id User. Defaults to the current user.
	 */
	public static function reset( mixed $kind, int $user_id = 0 ): void {
		$user_id = $user_id > 0 ? $user_id : get_current_user_id();
		$kind    = self::sanitize_kind( $kind );
		if ( $user_id <= 0 || '' === $kind ) {
			return;
		}

		$key = self::key( $kind );
		self::update(
			$user_id,
			static function ( array $entries ) use ( $key ): array {
				if ( isset( $entries[ $key ] ) ) {
					$entries[ $key ]['notes'] = array();
				}
				return $entries;
			}
		);
	}

	/**
	 * Get the offer to stop flagging a kind, when it is due.
	 *
	 * It is due once the user has dismissed enough notes of the kind and
	 * their reviews don't already follow the proposed rule.
	 *
	 * @param  string $kind    Kind.
	 * @param  int    $user_id User. Defaults to the current user.
	 * @return array{kind: string, text: string, count: int}|null Offer, or null.
	 */
	public static function get_offer( string $kind, int $user_id = 0 ): ?array {
		$user_id = $user_id > 0 ? $user_id : get_current_user_id();
		$kind    = self::sanitize_kind( $kind );
		if ( $user_id <= 0 || '' === $kind ) {
			return null;
		}

		$entry = self::get_entries( $user_id )[ self::key( $kind ) ] ?? null;
		$count = null === $entry ? 0 : count( $entry['notes'] );
		if ( $count < self::get_threshold() ) {
			return null;
		}

		$text = self::proposed_rule( null === $entry ? $kind : $entry['kind'] );
		if ( '' === $text || House_Style::has_rule( $text, $user_id ) ) {
			return null;
		}

		return array(
			'kind'  => null === $entry ? $kind : $entry['kind'],
			'text'  => $text,
			'count' => $count,
		);
	}

	/**
	 * The rule proposed for a kind.
	 *
	 * @param  string $kind Kind.
	 * @return string Rule text, or an empty string when it would not be a valid rule.
	 */
	public static function proposed_rule( string $kind ): string {
		/* translators: %s: what the notes flag, as the AI named it, for example "passive voice". */
		$text = House_Style::sanitize_rule( sprintf( __( 'Don\'t flag %s.', 'fresh-eyes' ), $kind ) );
		return House_Style::is_too_long( $text ) ? '' : $text;
	}

	/**
	 * Dismissals of one kind before the offer.
	 *
	 * @return int Between 2 and 10.
	 */
	public static function get_threshold(): int {
		/**
		 * Filters how many notes of one kind a user dismisses before Fresh Eyes
		 * offers to stop flagging it.
		 *
		 * @param int $threshold Dismissals. Kept between 2 and 10.
		 */
		$threshold = apply_filters( 'ai_feedback_dismissal_rule_threshold', self::DEFAULT_THRESHOLD );
		/**
		 * A filter can return anything.
		 *
		 * @var mixed $threshold
		 */

		return is_numeric( $threshold ) ? max( 2, min( 10, (int) $threshold ) ) : self::DEFAULT_THRESHOLD;
	}

	/**
	 * Kinds the user has dismissed, most recent first, for the review prompt
	 * to reuse, so the same kind of note gets the same name.
	 *
	 * @param  int $user_id User ID.
	 * @return list<string> Kinds.
	 */
	public static function get_prompt_kinds( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		$kinds = array();
		foreach ( array_reverse( self::get_entries( $user_id ) ) as $entry ) {
			if ( array() !== $entry['notes'] ) {
				$kinds[] = $entry['kind'];
			}
		}
		return array_slice( $kinds, 0, self::MAX_PROMPT_KINDS );
	}

	/**
	 * Register the personal data exporter for dismissal counts.
	 *
	 * @param  array<string, mixed> $exporters Registered exporters.
	 * @return array<string, mixed>
	 */
	public static function register_exporter( array $exporters ): array {
		$exporters[ self::USER_META_KEY ] = array(
			'exporter_friendly_name' => __( 'Fresh Eyes dismissed notes', 'fresh-eyes' ),
			'callback'               => array( self::class, 'export_personal_data' ),
		);
		return $exporters;
	}

	/**
	 * Register the personal data eraser for dismissal counts.
	 *
	 * @param  array<string, mixed> $erasers Registered erasers.
	 * @return array<string, mixed>
	 */
	public static function register_eraser( array $erasers ): array {
		$erasers[ self::USER_META_KEY ] = array(
			'eraser_friendly_name' => __( 'Fresh Eyes dismissed notes', 'fresh-eyes' ),
			'callback'             => array( self::class, 'erase_personal_data' ),
		);
		return $erasers;
	}

	/**
	 * Export a user's dismissal counts, on every site.
	 *
	 * @param  string $email_address User email address.
	 * @return array{data: list<array<string, mixed>>, done: bool}
	 */
	public static function export_personal_data( string $email_address ): array {
		$user  = get_user_by( 'email', $email_address );
		$items = array();
		if ( $user ) {
			foreach ( self::get_user_keys( (int) $user->ID ) as $meta_key ) {
				foreach ( self::normalize( get_user_meta( (int) $user->ID, $meta_key, true ) ) as $key => $entry ) {
					$items[] = array(
						'group_id'    => 'ai-feedback-dismissed-kinds',
						'group_label' => __( 'Fresh Eyes dismissed notes', 'fresh-eyes' ),
						'item_id'     => 'ai-feedback-dismissed-kinds-' . $meta_key . '-' . md5( $key ),
						'data'        => array(
							array(
								'name'  => __( 'Kind of note', 'fresh-eyes' ),
								'value' => $entry['kind'],
							),
							array(
								'name'  => __( 'Dismissed', 'fresh-eyes' ),
								'value' => (string) count( $entry['notes'] ),
							),
						),
					);
				}
			}
		}

		return array(
			'data' => $items,
			'done' => true,
		);
	}

	/**
	 * Erase a user's dismissal counts, on every site.
	 *
	 * @param  string $email_address User email address.
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public static function erase_personal_data( string $email_address ): array {
		$user    = get_user_by( 'email', $email_address );
		$removed = false;
		if ( $user ) {
			foreach ( self::get_user_keys( (int) $user->ID ) as $meta_key ) {
				if ( array() !== self::normalize( get_user_meta( (int) $user->ID, $meta_key, true ) ) ) {
					$removed = true;
				}
				delete_user_meta( (int) $user->ID, $meta_key );
			}
		}

		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/**
	 * User meta key of dismissals on a site: the site's table prefix, then
	 * USER_META_KEY, as House_Style::user_meta_key() does for rules.
	 *
	 * @return string Meta key.
	 */
	public static function user_meta_key(): string {
		global $wpdb;
		$prefix = is_object( $wpdb ) && method_exists( $wpdb, 'get_blog_prefix' ) ? $wpdb->get_blog_prefix() : '';
		return ( is_string( $prefix ) ? $prefix : '' ) . self::USER_META_KEY;
	}

	/**
	 * Pattern matching the user meta key of dismissals on any site.
	 *
	 * @return string Regular expression.
	 */
	public static function user_meta_key_pattern(): string {
		global $wpdb;
		$base = is_object( $wpdb ) && isset( $wpdb->base_prefix ) && is_string( $wpdb->base_prefix ) ? $wpdb->base_prefix : '';
		return '/^' . preg_quote( $base, '/' ) . '(?:\d+_)?' . preg_quote( self::USER_META_KEY, '/' ) . '$/';
	}

	/**
	 * Every user meta key holding the user's dismissals, on any site.
	 *
	 * @param  int $user_id User ID.
	 * @return list<string> Meta keys.
	 */
	private static function get_user_keys( int $user_id ): array {
		$meta = get_user_meta( $user_id );
		$keys = array();
		foreach ( array_keys( is_array( $meta ) ? $meta : array() ) as $key ) {
			if ( is_string( $key ) && preg_match( self::user_meta_key_pattern(), $key ) ) {
				$keys[] = $key;
			}
		}
		return $keys;
	}

	/**
	 * Get a user's dismissals on this site.
	 *
	 * @param  int $user_id User ID.
	 * @return array<string, array{kind: string, notes: list<int>, time: int}> Entries by comparison key, least recent first.
	 */
	private static function get_entries( int $user_id ): array {
		return self::normalize( get_user_meta( $user_id, self::user_meta_key(), true ) );
	}

	/**
	 * Check stored dismissals, dropping malformed entries.
	 *
	 * @param  mixed $stored Stored value.
	 * @return array<string, array{kind: string, notes: list<int>, time: int}> Entries by comparison key.
	 */
	private static function normalize( mixed $stored ): array {
		$entries = array();
		foreach ( is_array( $stored ) ? $stored : array() as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$kind = self::sanitize_kind( $entry['kind'] ?? null );
			if ( '' === $kind ) {
				continue;
			}
			$notes = array();
			foreach ( is_array( $entry['notes'] ?? null ) ? $entry['notes'] : array() as $note_id ) {
				if ( is_int( $note_id ) && $note_id > 0 && ! in_array( $note_id, $notes, true ) ) {
					$notes[] = $note_id;
				}
			}
			$entries[ self::key( $kind ) ] = array(
				'kind'  => $kind,
				'notes' => array_slice( $notes, -self::MAX_NOTES_PER_KIND ),
				'time'  => is_int( $entry['time'] ?? null ) ? $entry['time'] : 0,
			);
		}
		return array_slice( $entries, -self::MAX_KINDS, null, true );
	}

	/**
	 * Change a user's dismissals, dropping the least recent kinds over the cap.
	 *
	 * The write only lands if the stored value is still the one read, so two
	 * dismissals at once (say, from two tabs) can't drop each other's count.
	 * A lost race reads again and retries.
	 *
	 * @param int      $user_id User ID.
	 * @param callable $change  Takes the entries and returns them changed.
	 * @phpstan-param callable(array<string, array{kind: string, notes: list<int>, time: int}>): array<string, array{kind: string, notes: list<int>, time: int}> $change
	 */
	private static function update( int $user_id, callable $change ): void {
		$meta_key = self::user_meta_key();
		for ( $attempt = 0; $attempt < self::MAX_SAVE_ATTEMPTS; $attempt++ ) {
			$stored  = get_user_meta( $user_id, $meta_key, true );
			$entries = array_values( array_slice( $change( self::normalize( $stored ) ), -self::MAX_KINDS, null, true ) );
			if ( $entries === $stored ) {
				return;
			}

			// update_user_meta() and add_user_meta() unslash, which would drop
			// backslashes from kinds. The previous value is compared as stored.
			$saved = metadata_exists( 'user', $user_id, $meta_key )
				? update_user_meta( $user_id, $meta_key, wp_slash( $entries ), $stored )
				: false !== add_user_meta( $user_id, $meta_key, wp_slash( $entries ), true );
			if ( $saved ) {
				return;
			}

			// Someone else saved first. Read their value, not a cached one.
			wp_cache_delete( $user_id, 'user_meta' );
		}
	}

	/**
	 * Key for comparing kinds, ignoring case and spacing.
	 *
	 * @param  string $kind Kind.
	 * @return string
	 */
	private static function key( string $kind ): string {
		// Prefixed, so a kind made of digits never becomes an integer array key.
		return 'k:' . preg_replace( '/\s+/u', ' ', mb_strtolower( trim( $kind ) ) );
	}
}
