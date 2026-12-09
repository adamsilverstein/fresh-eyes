<?php
/**
 * Tests for the strength notes preference.
 *
 * @package AI_Feedback\Tests
 */

namespace AI_Feedback\Tests;

use PHPUnit\Framework\TestCase;
use AI_Feedback\Strength_Notes;
use AI_Feedback\Settings_Controller;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Test cases for the strength notes setting.
 */
class SettingsControllerStrengthNotesTest extends TestCase {

	/**
	 * ID of the user making the requests.
	 */
	private const USER_ID = 7;

	/**
	 * Reset stored options, user meta and the acting user between tests.
	 */
	protected function setUp(): void {
		$GLOBALS['test_options']         = array();
		$GLOBALS['test_transients']      = array();
		$GLOBALS['test_user_meta']       = array();
		$GLOBALS['test_current_user_id'] = self::USER_ID;
	}

	/**
	 * Clean up globals.
	 */
	protected function tearDown(): void {
		unset(
			$GLOBALS['test_options'],
			$GLOBALS['test_transients'],
			$GLOBALS['test_user_meta'],
			$GLOBALS['test_current_user_id'],
			$GLOBALS['test_filter_results']
		);
	}

	/**
	 * Save settings and return the response data.
	 *
	 * @param  array<string, mixed> $params Request parameters.
	 * @return mixed Response data, or the WP_Error.
	 */
	private function update( array $params ): mixed {
		$request = new WP_REST_Request();
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$response = ( new Settings_Controller() )->update_settings( $request );
		return $response instanceof WP_REST_Response ? $response->get_data() : $response;
	}

	/**
	 * Read the settings the current user sees.
	 *
	 * @return array<mixed>
	 */
	private function get_settings(): array {
		$response = ( new Settings_Controller() )->get_settings( new WP_REST_Request() );
		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$data = $response->get_data();
		$this->assertIsArray( $data );
		return $data;
	}

	/**
	 * Strength notes are off until a user turns them on.
	 */
	public function test_off_by_default(): void {
		$this->assertFalse( $this->get_settings()['strength_notes'] );
	}

	/**
	 * The preference persists per user and can be turned off again.
	 */
	public function test_persists_per_user(): void {
		$data = $this->update( array( 'strength_notes' => true ) );

		$this->assertIsArray( $data );
		$this->assertTrue( $data['strength_notes'] );
		$this->assertSame( '1', get_user_meta( self::USER_ID, Strength_Notes::PREFERENCE, true ) );
		$this->assertFalse( get_option( Strength_Notes::PREFERENCE ) );

		// Another user still has them off.
		$GLOBALS['test_current_user_id'] = 8;
		$this->assertFalse( $this->get_settings()['strength_notes'] );

		$GLOBALS['test_current_user_id'] = self::USER_ID;
		$data                            = $this->update( array( 'strength_notes' => false ) );
		$this->assertIsArray( $data );
		$this->assertFalse( $data['strength_notes'] );
	}

	/**
	 * A site default turns them on for users without a preference.
	 */
	public function test_site_default(): void {
		update_option( Strength_Notes::PREFERENCE, '1' );

		$this->assertTrue( $this->get_settings()['strength_notes'] );
	}
}
