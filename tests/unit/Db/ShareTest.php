<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\Share;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ShareTest extends TestCase {
	public static function nodeTypes(): array {
		return [
			'table' => ['table', true],
			'view' => ['view', true],
			'application' => ['context', false],
			'form page' => ['page', false],
		];
	}

	#[DataProvider('nodeTypes')]
	public function testOnlyAShareOfATableOrViewIsOne(string $nodeType, bool $expected): void {
		$share = new Share();
		$share->setNodeType($nodeType);

		$this->assertSame($expected, $share->isOfTableOrView());
	}
}
