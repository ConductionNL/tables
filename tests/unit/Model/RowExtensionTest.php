<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Model;

use InvalidArgumentException;
use OCA\Tables\Model\RowExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RowExtensionTest extends TestCase {
	public function testWithoutExtendNothingIsExtended(): void {
		$this->assertTrue(RowExtension::createFromRequest(null)->isEmpty());
	}

	public function testNamesAreTrimmedAndKeptOnce(): void {
		$this->assertSame(['owner', 'reviewer'], RowExtension::createFromRequest(' owner,reviewer ,owner')->fields);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function emptyEntry(): array {
		return [
			'nothing' => [''],
			'a trailing comma' => ['owner,'],
			'two commas' => ['owner,,reviewer'],
			'a blank name' => ['owner, ,reviewer'],
		];
	}

	#[DataProvider('emptyEntry')]
	public function testAnEmptyEntryIsRejected(string $extend): void {
		$this->expectException(InvalidArgumentException::class);
		RowExtension::createFromRequest($extend);
	}
}
