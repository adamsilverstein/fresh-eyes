<?php
/**
 * Tests for feedback on a synced pattern in Response_Parser.
 *
 * @package AI_Feedback\Tests
 */

namespace AI_Feedback\Tests;

use PHPUnit\Framework\TestCase;
use AI_Feedback\Response_Parser;

/**
 * A synced pattern's text belongs to the pattern, shared with other posts,
 * so its feedback is kept without any edit.
 */
class ResponseParserSyncedPatternTest extends TestCase {

	/**
	 * Parser instance.
	 *
	 * @var Response_Parser
	 */
	private Response_Parser $parser;

	/**
	 * Set up test fixtures.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->parser = new Response_Parser();
	}

	/**
	 * Reviewed blocks: a paragraph, and a synced pattern as the editor sends it.
	 *
	 * @return list<array<string, string>>
	 */
	private static function blocks(): array {
		return array(
			array(
				'clientId' => 'paragraph',
				'name'     => 'core/paragraph',
				'content'  => 'The post has a teh typo.',
			),
			array(
				'clientId' => 'pattern',
				'name'     => 'core/block',
				'content'  => "Sign up for teh newsletter.\n\nWe write every week.",
			),
		);
	}

	/**
	 * Parse review feedback items against the reviewed blocks.
	 *
	 * @param list<array<string, mixed>> $items Feedback items.
	 * @return list<array<string, mixed>> Parsed feedback.
	 */
	private function parse( array $items ): array {
		$result = $this->parser->parse_feedback(
			(string) json_encode(
				array(
					'summary'  => 'Summary.',
					'feedback' => $items,
				)
			),
			self::blocks()
		);
		$this->assertIsArray( $result );

		/** @var list<array<string, mixed>> $feedback */
		$feedback = $result['feedback'];
		return $feedback;
	}

	/**
	 * A feedback item with an edit.
	 *
	 * @param string               $block_id Block the feedback is on.
	 * @param array<string, mixed> $edit     The edit, keyed by its field.
	 * @param string               $category Category.
	 * @return array<string, mixed>
	 */
	private static function item( string $block_id, array $edit, string $category = 'content' ): array {
		return array_merge(
			array(
				'block_id' => $block_id,
				'category' => $category,
				'severity' => 'suggestion',
				'title'    => 'A title',
				'feedback' => 'Some feedback.',
			),
			$edit
		);
	}

	/**
	 * Edits a review may propose.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function edit_provider(): array {
		return array(
			'quick fix'    => array(
				array(
					'quick_fix' => array(
						'find'    => 'teh newsletter',
						'replace' => 'the newsletter',
					),
				),
			),
			'block action' => array( array( 'block_action' => array( 'type' => 'remove_block' ) ) ),
			'block change' => array(
				array(
					'block_change' => array(
						'type' => 'split',
						'at'   => 'We write',
					),
				),
			),
		);
	}

	/**
	 * Feedback on a synced pattern is kept, without its edit.
	 *
	 * @dataProvider edit_provider
	 *
	 * @param array<string, mixed> $edit The edit.
	 */
	public function test_keeps_feedback_on_a_synced_pattern_without_its_edit( array $edit ): void {
		$feedback = $this->parse( array( self::item( 'pattern', $edit ) ) );

		$this->assertCount( 1, $feedback );
		$this->assertSame( 'pattern', $feedback[0]['block_id'] );
		$this->assertSame( 'core/block', $feedback[0]['block_name'] );
		$this->assertArrayNotHasKey( 'quick_fix', $feedback[0] );
		$this->assertArrayNotHasKey( 'block_action', $feedback[0] );
		$this->assertArrayNotHasKey( 'block_change', $feedback[0] );
	}

	/**
	 * The post's own blocks keep their edits.
	 */
	public function test_keeps_a_quick_fix_on_the_posts_own_block(): void {
		$feedback = $this->parse(
			array(
				self::item(
					'paragraph',
					array(
						'quick_fix' => array(
							'find'    => 'teh typo',
							'replace' => 'the typo',
						),
					)
				),
			)
		);

		$this->assertCount( 1, $feedback );
		$this->assertArrayHasKey( 'quick_fix', $feedback[0] );
	}

	/**
	 * A proofreading item is a quick fix, which a synced pattern can't take,
	 * so it is dropped. The prompt asks for these as content feedback.
	 */
	public function test_drops_a_proofreading_item_on_a_synced_pattern(): void {
		$feedback = $this->parse(
			array(
				self::item(
					'pattern',
					array(
						'quick_fix' => array(
							'find'    => 'teh newsletter',
							'replace' => 'the newsletter',
						),
					),
					'grammar'
				),
			)
		);

		$this->assertSame( array(), $feedback );
	}

	/**
	 * Another block can still be moved next to a synced pattern.
	 */
	public function test_keeps_a_move_next_to_a_synced_pattern(): void {
		$feedback = $this->parse(
			array(
				self::item(
					'paragraph',
					array(
						'block_action' => array(
							'type'            => 'move_block',
							'position'        => 'after',
							'target_block_id' => 'pattern',
						),
					)
				),
			)
		);

		$this->assertCount( 1, $feedback );
		$this->assertArrayHasKey( 'block_action', $feedback[0] );
	}

	/**
	 * Only the synced pattern block is read-only.
	 */
	public function test_is_read_only_block(): void {
		$this->assertTrue( Response_Parser::is_read_only_block( 'core/block' ) );
		$this->assertFalse( Response_Parser::is_read_only_block( 'core/paragraph' ) );
		$this->assertFalse( Response_Parser::is_read_only_block( '' ) );
	}
}
