<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Search;

use OCA\Tables\Search\SearchTokenizer;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

class SearchTokenizerTest extends TestCase {
	private function tokenizer(string $language = 'en'): SearchTokenizer {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->with('default_language', 'en')->willReturn($language);
		return new SearchTokenizer($config);
	}

	public function testFoldsCaseAndAccents(): void {
		$this->assertSame('creme brulee cafe', SearchTokenizer::fold('Crème BRÛLÉE Café'));
	}

	public function testIndexesEveryPrefixFromThreeCharactersOn(): void {
		$this->assertSame(['caf', 'cafe'], $this->tokenizer()->indexTokens('Café'));
	}

	public function testASearchForCafeFindsCafeWithAnAccent(): void {
		$tokenizer = $this->tokenizer();

		$this->assertSame(['cafe'], $tokenizer->queryTokens('CAFÉ'));
		$this->assertContains('cafe', $tokenizer->indexTokens('café'));
	}

	public function testSplitsOnEverythingButLettersAndDigits(): void {
		$this->assertSame(['jane', 'example', 'org'], $this->tokenizer()->queryTokens('jane@example.org'));
		$this->assertSame(['1234'], $this->tokenizer()->queryTokens('1234-AB'));
	}

	public function testLeavesOutShortWordsAndStopWords(): void {
		$this->assertSame(['report', 'march'], $this->tokenizer()->queryTokens('The report of March is in'));
		$this->assertSame([], $this->tokenizer()->queryTokens('to be'));
	}

	public function testUsesTheStopWordsOfTheDefaultLanguage(): void {
		$this->assertSame(['verslag', 'maart'], $this->tokenizer('nl_NL')->queryTokens('Het verslag van maart'));
		$this->assertSame(['het', 'verslag', 'van', 'maart'], $this->tokenizer('sv')->queryTokens('Het verslag van maart'));
	}

	public function testLongWordsAreIndexedAndSearchedByTheirFirstTwentyCharacters(): void {
		$word = 'Rechtsschutzversicherungsgesellschaften';
		$tokenizer = $this->tokenizer();

		$this->assertSame([mb_substr(mb_strtolower($word), 0, 20)], $tokenizer->queryTokens($word));
		$this->assertContains($tokenizer->queryTokens($word)[0], $tokenizer->indexTokens($word));
		$this->assertCount(18, $tokenizer->indexTokens($word), 'prefixes of 3 to 20 characters');
	}
}
