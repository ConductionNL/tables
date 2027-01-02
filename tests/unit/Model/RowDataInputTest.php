<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Model;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Model\RowDataInput;
use PHPUnit\Framework\TestCase;

class RowDataInputTest extends TestCase {
	private function cells(RowDataInput $input): array {
		return iterator_to_array($input, false);
	}

	public function testTheListFormIsRead(): void {
		$input = RowDataInput::fromArray([
			['columnId' => 4, 'value' => 'Open'],
			['columnId' => 9, 'value' => 12],
		]);

		$this->assertSame([
			['columnId' => 4, 'value' => 'Open'],
			['columnId' => 9, 'value' => 12],
		], $this->cells($input));
	}

	public function testDataKeyedByColumnIdIsRead(): void {
		$input = RowDataInput::fromArray(json_decode('{"4": "Open", "9": 12}', true));

		$this->assertSame([
			['columnId' => 4, 'value' => 'Open'],
			['columnId' => 9, 'value' => 12],
		], $this->cells($input));
	}

	public function testAKeyedValueThatIsAnObjectStaysTheValue(): void {
		$link = ['title' => 'Docs', 'url' => 'https://example.com', 'providerId' => 'url'];
		$input = RowDataInput::fromArray(['5' => $link]);

		$this->assertSame([['columnId' => 5, 'value' => $link]], $this->cells($input));
	}

	public function testAKeyedJsonValueWithAColumnIdKeyStaysTheValueOfItsColumn(): void {
		$value = ['columnId' => 3, 'value' => 'x'];
		$input = RowDataInput::fromArray(json_decode('{"12": {"columnId": 3, "value": "x"}, "14": "y"}', true));

		$this->assertSame([['columnId' => 12, 'value' => $value], ['columnId' => 14, 'value' => 'y']], $this->cells($input));
		$this->assertSame([['columnId' => 12, 'value' => ['columnId' => 3]]], $this->cells(RowDataInput::fromArray(['12' => ['columnId' => 3]])));
	}

	public function testAKeyThatIsNoColumnIdIsRefused(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('status is not a column id.');

		RowDataInput::fromArray(['status' => 'Open']);
	}
}
