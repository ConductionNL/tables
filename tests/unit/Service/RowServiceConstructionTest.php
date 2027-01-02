<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Service\ColumnDefaults;
use OCA\Tables\Service\RowService;
use PHPUnit\Framework\TestCase;

class RowServiceConstructionTest extends TestCase {
	public function testColumnDefaultsIsARequiredDependency(): void {
		$parameter = null;
		foreach ((new \ReflectionMethod(RowService::class, '__construct'))->getParameters() as $candidate) {
			if ((string)$candidate->getType() === ColumnDefaults::class || (string)$candidate->getType() === '?' . ColumnDefaults::class) {
				$parameter = $candidate;
			}
		}
		self::assertNotNull($parameter, 'RowService takes ColumnDefaults');
		self::assertFalse($parameter->isOptional(), 'ColumnDefaults has no default value');
		self::assertFalse($parameter->allowsNull(), 'ColumnDefaults is not nullable');
	}

	public function testToRowDataInputKeepsItsOwnDocblock(): void {
		$doc = (string)(new \ReflectionMethod(RowService::class, 'toRowDataInput'))->getDocComment();
		self::assertStringContainsString('@return array{0: RowDataInput', $doc);
		self::assertStringContainsString('@throws InternalError', $doc);
	}
}
