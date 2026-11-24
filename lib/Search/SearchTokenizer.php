<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Search;

use OCP\IConfig;

/**
 * Turns cell text into the tokens of the search index, and a search into the tokens it looks up.
 * Both sides are lower-cased and accent-folded, so café finds cafe, and both drop the stop words
 * of the instance's default language and words shorter than three characters.
 *
 * The index stores every prefix of a token from three characters on, so a search for a word's
 * beginning is an equality lookup, which every supported database answers from a plain index.
 */
class SearchTokenizer {
	public const MIN_LENGTH = 3;
	/** Longer tokens are indexed and looked up by their first characters only */
	public const MAX_LENGTH = 20;

	/** @var array<string, true>|null */
	private ?array $stopWords = null;

	public function __construct(
		private readonly IConfig $config,
	) {
	}

	/**
	 * The tokens a text is found by: every prefix of each of its words, from MIN_LENGTH up.
	 *
	 * @return list<string>
	 */
	public function indexTokens(string $text): array {
		$tokens = [];
		foreach ($this->words($text) as $word) {
			$length = min(mb_strlen($word), self::MAX_LENGTH);
			for ($prefixLength = self::MIN_LENGTH; $prefixLength <= $length; $prefixLength++) {
				$tokens[mb_substr($word, 0, $prefixLength)] = true;
			}
		}
		return array_map(strval(...), array_keys($tokens));
	}

	/**
	 * The tokens a search looks up; a row has to have each of them.
	 *
	 * @return list<string> empty when the search has no word the index can find
	 */
	public function queryTokens(string $search): array {
		$tokens = [];
		foreach ($this->words($search) as $word) {
			$tokens[mb_substr($word, 0, self::MAX_LENGTH)] = true;
		}
		return array_map(strval(...), array_keys($tokens));
	}

	/**
	 * @return list<string>
	 */
	private function words(string $text): array {
		$words = preg_split('/[^\p{L}\p{N}]+/u', self::fold($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
		$stopWords = $this->stopWords();
		return array_values(array_filter(
			$words,
			static fn (string $word): bool => mb_strlen($word) >= self::MIN_LENGTH && !isset($stopWords[$word]),
		));
	}

	/**
	 * Lower-cases and removes accents.
	 */
	public static function fold(string $text): string {
		$text = mb_strtolower($text);
		$decomposed = \Normalizer::normalize($text, \Normalizer::FORM_D);
		if ($decomposed === false) {
			return $text;
		}
		return (string)preg_replace('/\p{Mn}+/u', '', $decomposed);
	}

	/**
	 * @return array<string, true>
	 */
	private function stopWords(): array {
		if ($this->stopWords === null) {
			$language = strtolower(substr($this->config->getSystemValueString('default_language', 'en'), 0, 2));
			$this->stopWords = array_fill_keys(array_map(self::fold(...), StopWords::forLanguage($language)), true);
		}
		return $this->stopWords;
	}
}
