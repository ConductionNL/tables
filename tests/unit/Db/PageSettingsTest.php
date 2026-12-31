<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\Page;
use PHPUnit\Framework\TestCase;

class PageSettingsTest extends TestCase {
	public function testStoredSettingsAreReadAsAnObjectOrNull(): void {
		self::assertSame(['features' => []], Page::decodeSettings('{"features":[]}'));
		self::assertNull(Page::decodeSettings(null));
		self::assertNull(Page::decodeSettings(''));
		self::assertNull(Page::decodeSettings('"a string"'));
		self::assertNull(Page::decodeSettings('{not json'));
		self::assertNull(Page::decodeSettings(42));
	}

	public function testAPageAnswersWithItsDecodedSettings(): void {
		$page = new Page();
		$page->setSettings('{"roadmap":[{"title":"Charts","description":"","status":"done"}]}');

		self::assertSame(['roadmap' => [['title' => 'Charts', 'description' => '', 'status' => 'done']]], $page->jsonSerialize()['settings']);
	}
}
