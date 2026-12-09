<?php
/**
 * Core's AiClient entry point, handing out the fake registry from
 * fake-ai-client.php.
 *
 * @package AI_Feedback\Tests
 */

// phpcs:disable

namespace WordPress\AiClient;

class AiClient {
	public static function defaultRegistry(): object {
		return new \Fake_Core_Registry();
	}
}

namespace WordPress\AiClient\Tools\DTO;

/**
 * Core's web search config, with the allowed and disallowed domains.
 */
class WebSearch {
	public function __construct( public array $allowedDomains = array(), public array $disallowedDomains = array() ) {}
}
