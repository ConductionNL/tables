<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Helper;

use OCA\Tables\Helper\ApiUserId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ApiUserIdTest extends TestCase {
	/**
	 * @return array<string, array{?string, string|false|null, ?string}>
	 */
	public static function cases(): array {
		return [
			'a signed in user keeps the id' => ['alice', '/apps/tables/api/2/applications', 'alice'],
			'a signed in user on a public route keeps the id' => ['alice', '/apps/tables/api/2/public/abcdefghijklmnop/rows', 'alice'],
			'no session on an api/2 route gets an empty id' => [null, '/apps/tables/api/2/applications', ''],
			'no session on a nested api/2 route gets an empty id' => [null, '/apps/tables/api/2/tables/4/rows', ''],
			'no session on a public api/2 route stays null' => [null, '/apps/tables/api/2/public/abcdefghijklmnop/form', null],
			'no session on a public share page stays null' => [null, '/apps/tables/s/abcdefghijklmnop', null],
			'no session on api/1 stays null' => [null, '/apps/tables/api/1/tables', null],
			'no session on another app stays null' => [null, '/apps/files/api/2/x', null],
			'no request path, as on the command line, stays null' => [null, false, null],
		];
	}

	#[DataProvider('cases')]
	public function testResolve(?string $session, string|false|null $path, ?string $expected): void {
		$this->assertSame($expected, ApiUserId::resolve($session, $path));
	}
}
