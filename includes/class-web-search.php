<?php
/**
 * Web Search
 *
 * Lets an answer to a mention search the web, when the site opts in, the
 * model supports it and the pages it found can be read back.
 *
 * @package AI_Feedback
 */

namespace AI_Feedback;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Web search for research requests in mentions.
 *
 * A search is only useful if the plugin can tell which pages it returned:
 * those pages are the only links an answer may add. Core's AI Client can
 * turn search on, but as of php-ai-client 1.5.1 its results carry no source
 * data (WordPress/php-ai-client#277). Search stays off until they do, or
 * until a site supplies the sources through `ai_feedback_web_search_sources`.
 */
class Web_Search {

	/**
	 * Error code: the pinned model can't search the web.
	 */
	public const ERROR_UNSUPPORTED = 'ai_feedback_web_search_unsupported';

	/**
	 * Most sources listed under an answer.
	 */
	public const MAX_SOURCES = 5;

	/**
	 * Longest source address kept.
	 */
	private const MAX_URL_LENGTH = 2048;

	/**
	 * Longest source title kept.
	 */
	private const MAX_TITLE_LENGTH = 200;

	/**
	 * Words that may sit between a verb and what it asks for, as in "add some good sources".
	 */
	private const RESEARCH_FILLER = '(?:(?:a|an|some|the|more|any|good|reliable|credible|real|its|their|a\\s+few)\\s+)*';

	/**
	 * Phrases that ask for research, sources or a fact check.
	 *
	 * A search is billed, so a word like "link", "data" or "reference" alone,
	 * as in "remove this link" or "rewrite this with more data", doesn't
	 * count: it needs a verb that asks for one.
	 */
	private const RESEARCH_PATTERN = '/\\b(?:'
		// Verbs that ask for research on their own.
		. 'research\\w*|cite[sd]?|citing|fact[- ]?check\\w*|look\\s+(?:\\w+\\s+)?up(?![\\w-])|back\\s+(?:\\w+\\s+)?up\\s+with'
		// Sources or evidence for something.
		. '|(?:sources?|evidence|citations?)\\s+for'
		// A verb asking for sources, evidence or a study.
		. '|(?:find|add|give|include|provide|need|want|link\\s+to)\\s+' . self::RESEARCH_FILLER . '(?:sources?|references?|citations?|evidence|stud(?:y|ies))'
		// Links only when found or given, so adding a link to a page doesn't count.
		. '|(?:find|give|provide|with)\\s+' . self::RESEARCH_FILLER . '(?:sources?|references?|citations?|links?)'
		// Data only when found, so rewriting with more data doesn't count.
		. '|(?:find|provide)\\s+' . self::RESEARCH_FILLER . 'data'
		. ')\\b/i';

	/**
	 * Whether a request asks for research, sources or links.
	 *
	 * @param string $text Text of the note that asks.
	 * @return bool
	 */
	public static function is_research_request( string $text ): bool {
		return 1 === preg_match( self::RESEARCH_PATTERN, wp_strip_all_tags( $text ) );
	}

	/**
	 * Whether answers to mentions may search the web.
	 *
	 * Off by default, since providers bill searches on top of tokens, and
	 * only on when the sources a search found can be read.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		/**
		 * Filters whether an answer to a research request in a mention may
		 * search the web, on models that support it.
		 *
		 * @param bool $enabled Whether to search. Default false.
		 */
		if ( true !== apply_filters( 'ai_feedback_mention_web_search', false ) ) {
			return false;
		}
		return self::can_read_sources();
	}

	/**
	 * Whether the sources a search found can be read from an AI result.
	 *
	 * True once core's message parts carry citations, or when a site
	 * fills `ai_feedback_web_search_sources` itself and says so here.
	 *
	 * @return bool
	 */
	public static function can_read_sources(): bool {
		$core = method_exists( 'WordPress\AiClient\Messages\DTO\MessagePart', 'getCitations' );

		/**
		 * Filters whether the sources of a web search can be read.
		 *
		 * Return true from a plugin that fills `ai_feedback_web_search_sources`.
		 *
		 * @param bool $readable Whether core's results carry citations.
		 */
		return true === apply_filters( 'ai_feedback_web_search_can_read_sources', $core );
	}

	/**
	 * Turns web search on for a core prompt builder, if its model supports it.
	 *
	 * @param object $builder Core prompt builder, pinned to a model.
	 * @return bool Whether search is on.
	 */
	public static function enable( object $builder ): bool {
		$web_search = 'WordPress\AiClient\Tools\DTO\WebSearch';
		if ( ! class_exists( $web_search ) ) {
			return false;
		}

		// Core's builder answers these through __call().
		$use_search   = array( $builder, 'using_web_search' );
		$is_supported = array( $builder, 'is_supported_for_text_generation' );
		if ( ! is_callable( $use_search ) || ! is_callable( $is_supported ) ) {
			return false;
		}

		try {
			// A config or provider error also reads as no search, so the
			// answer declines rather than failing. It is logged.
			$use_search( new $web_search() );
			return true === $is_supported();
		} catch ( \Throwable $e ) {
			Logger::debug( 'Web_Search: could not check support: ' . $e->getMessage() );
			return false;
		}
	}

	/**
	 * Reads the pages a search found from an AI result.
	 *
	 * @param mixed $result Core GenerativeAiResult.
	 * @return list<array{url: string, title: string}> Sources, without duplicates, at most MAX_SOURCES.
	 */
	public static function get_sources( mixed $result ): array {
		/**
		 * Filters the pages a web search found for an answer.
		 *
		 * Only these addresses may be linked in the answer, and they are
		 * listed under it.
		 *
		 * @param array<mixed> $sources Sources read from the result's citations,
		 *                              each with `url` and `title`.
		 * @param mixed        $result  Core GenerativeAiResult.
		 */
		$sources = apply_filters( 'ai_feedback_web_search_sources', self::read_citations( $result ), $result );

		return self::clean_sources( (array) $sources );
	}

	/**
	 * Lists sources for the end of an answer.
	 *
	 * @param list<array{url: string, title: string}> $sources Sources.
	 * @return string Plain text list, empty when there are none.
	 */
	public static function format_sources( array $sources ): string {
		if ( array() === $sources ) {
			return '';
		}

		$lines = array( __( 'Sources:', 'fresh-eyes' ) );
		foreach ( array_slice( $sources, 0, self::MAX_SOURCES ) as $source ) {
			$lines[] = '' === $source['title'] ? '- ' . $source['url'] : '- ' . $source['title'] . ' - ' . $source['url'];
		}
		return implode( "\n", $lines );
	}

	/**
	 * Reads citations from core's message parts.
	 *
	 * Written for the shape proposed in WordPress/php-ai-client#283: each
	 * part's getCitations() returns objects with getUrl() and getTitle().
	 * Returns nothing on a core without it.
	 *
	 * @param mixed $result Core GenerativeAiResult.
	 * @return list<array{url: mixed, title: mixed}>
	 */
	private static function read_citations( mixed $result ): array {
		if ( ! is_object( $result ) || ! method_exists( $result, 'getCandidates' ) ) {
			return array();
		}

		$sources = array();
		try {
			foreach ( (array) $result->getCandidates() as $candidate ) {
				$message = is_object( $candidate ) && method_exists( $candidate, 'getMessage' ) ? $candidate->getMessage() : null;
				$parts   = is_object( $message ) && method_exists( $message, 'getParts' ) ? (array) $message->getParts() : array();
				foreach ( $parts as $part ) {
					$citations = is_object( $part ) && method_exists( $part, 'getCitations' ) ? (array) $part->getCitations() : array();
					foreach ( $citations as $citation ) {
						if ( ! is_object( $citation ) || ! method_exists( $citation, 'getUrl' ) ) {
							continue;
						}
						$sources[] = array(
							'url'   => $citation->getUrl(),
							'title' => method_exists( $citation, 'getTitle' ) ? $citation->getTitle() : '',
						);
					}
				}
			}
		} catch ( \Throwable $e ) {
			Logger::debug( 'Web_Search: could not read citations: ' . $e->getMessage() );
		}
		return $sources;
	}

	/**
	 * Keeps the web addresses among sources, once each.
	 *
	 * @param array<mixed> $sources Sources from the result or the filter.
	 * @return list<array{url: string, title: string}>
	 */
	private static function clean_sources( array $sources ): array {
		$clean = array();
		$seen  = array();
		foreach ( $sources as $source ) {
			$url = is_array( $source ) && is_string( $source['url'] ?? null ) ? trim( $source['url'] ) : '';
			if ( '' === $url || strlen( $url ) > self::MAX_URL_LENGTH || 1 !== preg_match( '#^https?://[^\s"\'<>\[\]\\\\]+$#i', $url ) ) {
				continue;
			}
			// Scheme and host ignore case; the path doesn't.
			$key = (string) preg_replace_callback( '#^https?://[^/?\#]*#i', static fn ( array $origin ): string => strtolower( $origin[0] ), $url );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;

			$title   = is_string( $source['title'] ?? null ) ? $source['title'] : '';
			$title   = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $title ) ) );
			$clean[] = array(
				'url'   => $url,
				'title' => mb_substr( $title, 0, self::MAX_TITLE_LENGTH ),
			);
			// Only the listed pages may be linked, so the reader can see each.
			if ( count( $clean ) >= self::MAX_SOURCES ) {
				break;
			}
		}
		return $clean;
	}
}
