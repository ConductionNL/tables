<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service\ColumnTypes;

use OCA\Tables\Db\Column;
use OCA\Tables\Errors\BadRequestError;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class JsonBusinessTest extends TestCase {

	private JsonBusiness $business;
	private Column $column;

	public function setUp(): void {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->business = new JsonBusiness($this->createMock(LoggerInterface::class), $l10n);
		$this->column = new Column();
		$this->column->setTitle('Config');
	}

	public function testJsonTextAndJsonValuesAreAccepted(): void {
		foreach (['{"a":1}', '[1,2]', '"text"', '3', 'null', ['a' => [1, 2]], [1, 2], 3, true] as $value) {
			self::assertTrue($this->business->canBeParsed($value, $this->column));
			$this->business->validateValue($value, $this->column, 'alice', 1, null);
		}
	}

	public function testTextThatIsNotJsonIsRefused(): void {
		self::assertFalse($this->business->canBeParsed('{"a":', $this->column));

		$this->expectException(BadRequestError::class);
		$this->business->validateValue('{"a":', $this->column, 'alice', 1, null);
	}

	public function testAValueOverTheLimitIsRefused(): void {
		$this->business->validateValue('"' . str_repeat('a', JsonBusiness::MAX_BYTES - 2) . '"', $this->column, 'alice', 1, null);

		$this->expectException(BadRequestError::class);
		$this->business->validateValue('"' . str_repeat('a', JsonBusiness::MAX_BYTES - 1) . '"', $this->column, 'alice', 1, null);
	}
}
