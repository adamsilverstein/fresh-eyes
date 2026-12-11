<?php
/**
 * Tests for Web_Search.
 *
 * @package AI_Feedback\Tests
 */

namespace AI_Feedback\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AI_Feedback\Web_Search;

/**
 * Test cases for Web_Search.
 */
class WebSearchTest extends TestCase {

	/**
	 * Clear forced filter results.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['test_filter_results'] );
		parent::tearDown();
	}

	/**
	 * Requests for research, sources or links are told apart from others.
	 *
	 * @param string $text     Note text.
	 * @param bool   $research Whether it asks for research.
	 */
	#[DataProvider( 'provide_requests' )]
	public function test_is_research_request( string $text, bool $research ): void {
		$this->assertSame( $research, Web_Search::is_research_request( $text ) );
	}

	/**
	 * Requests and whether they ask for research.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public static function provide_requests(): array {
		return array(
			'research'        => array( '@fresh-eyes research these points', true ),
			'sources'         => array( '@fresh-eyes add sources', true ),
			'link'            => array( '<p>@fresh-eyes link to a study</p>', true ),
			'cite'            => array( '@fresh-eyes cite this', true ),
			'fact check'      => array( '@fresh-eyes fact-check the numbers', true ),
			'look it up'      => array( '@fresh-eyes look it up', true ),
			'sources for'     => array( '@fresh-eyes any sources for this?', true ),
			'add references'  => array( '@fresh-eyes add some good references', true ),
			'with sources'    => array( '@fresh-eyes back this claim with sources', true ),
			'find links'      => array( '@fresh-eyes find some links on this', true ),
			'find data'       => array( '@fresh-eyes find data on rainfall', true ),
			'need evidence'   => array( '@fresh-eyes we need more evidence', true ),
			'remove a link'   => array( '@fresh-eyes remove this link', false ),
			'with more data'  => array( '@fresh-eyes rewrite this with more data', false ),
			'with a study'    => array( '@fresh-eyes start with a study of the problem', false ),
			'add a link'      => array( '@fresh-eyes add a link to the homepage', false ),
			'include data'    => array( '@fresh-eyes include the data from table 2', false ),
			'look up-to-date' => array( '@fresh-eyes make it look up-to-date', false ),
			'a reference'     => array( '@fresh-eyes fix the reference to Chapter 2', false ),
			'verify grammar'  => array( '@fresh-eyes verify the grammar', false ),
			'simplify'        => array( '@fresh-eyes simplify this', false ),
			'tone'            => array( '@fresh-eyes adjust the tone', false ),
			'resourceful'     => array( '@fresh-eyes make it sound resourceful', false ),
			'word in markup'  => array( '<a href="https://example.com/sources">@fresh-eyes</a> shorten it', false ),
		);
	}

	/**
	 * Search is off unless the site opts in and the sources can be read.
	 */
	public function test_is_enabled(): void {
		$this->assertFalse( Web_Search::is_enabled() );
		$this->assertFalse( Web_Search::can_read_sources(), 'Core here has no citations.' );

		$GLOBALS['test_filter_results'] = array( 'ai_feedback_mention_web_search' => true );
		$this->assertFalse( Web_Search::is_enabled() );

		$GLOBALS['test_filter_results']['ai_feedback_web_search_can_read_sources'] = true;
		$this->assertTrue( Web_Search::is_enabled() );
	}

	/**
	 * Sources from the filter are kept only when they are web addresses.
	 */
	public function test_get_sources_from_filter(): void {
		$GLOBALS['test_filter_results'] = array(
			'ai_feedback_web_search_sources' => array(
				array(
					'url'   => ' https://example.com/a ',
					'title' => "Page\n  A",
				),
				array( 'url' => 'HTTPS://EXAMPLE.COM/a' ),
				array( 'url' => 'https://example.com/A' ),
				array( 'url' => 'ftp://example.com/b' ),
				array( 'url' => 'https://example.com/"><script>' ),
				array( 'url' => 'https://example.com/' . str_repeat( 'x', 2048 ) ),
				'https://example.com/not-an-array',
				array(
					'url'   => 'http://example.org/c',
					'title' => 42,
				),
			),
		);

		$this->assertSame(
			array(
				array(
					'url'   => 'https://example.com/a',
					'title' => 'Page A',
				),
				array(
					'url'   => 'https://example.com/A',
					'title' => '',
				),
				array(
					'url'   => 'http://example.org/c',
					'title' => '',
				),
			),
			Web_Search::get_sources( null )
		);
	}

	/**
	 * Only as many pages as are listed are kept, so every allowed link is shown.
	 */
	public function test_get_sources_keeps_the_listed_number(): void {
		$sources = array();
		for ( $i = 1; $i <= 8; $i++ ) {
			$sources[] = array( 'url' => 'https://example.com/' . $i );
		}
		$GLOBALS['test_filter_results'] = array( 'ai_feedback_web_search_sources' => $sources );

		$this->assertSame(
			array( 'https://example.com/1', 'https://example.com/2', 'https://example.com/3', 'https://example.com/4', 'https://example.com/5' ),
			array_column( Web_Search::get_sources( null ), 'url' )
		);
	}

	/**
	 * A filter that returns something other than a list finds nothing.
	 */
	public function test_get_sources_with_bad_filter_result(): void {
		$GLOBALS['test_filter_results'] = array( 'ai_feedback_web_search_sources' => 'https://example.com' );

		$this->assertSame( array(), Web_Search::get_sources( new \stdClass() ) );
	}

	/**
	 * Sources are listed one per line, at most five.
	 */
	public function test_format_sources(): void {
		$this->assertSame( '', Web_Search::format_sources( array() ) );

		$sources = array(
			array(
				'url'   => 'https://example.com/1',
				'title' => 'One',
			),
		);
		for ( $i = 2; $i <= 7; $i++ ) {
			$sources[] = array(
				'url'   => 'https://example.com/' . $i,
				'title' => '',
			);
		}

		$this->assertSame(
			"Sources:\n- One - https://example.com/1\n- https://example.com/2\n- https://example.com/3\n- https://example.com/4\n- https://example.com/5",
			Web_Search::format_sources( $sources )
		);
	}

	/**
	 * Without core's AI Client there is no search.
	 */
	public function test_enable_without_core_client(): void {
		$this->assertFalse( class_exists( 'WordPress\AiClient\Tools\DTO\WebSearch' ) );
		$this->assertFalse( Web_Search::enable( new \stdClass() ) );
	}
}
