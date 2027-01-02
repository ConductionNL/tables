<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Model;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Model\RoadmapSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RoadmapSettingsTest extends TestCase {
	public function testEmptySettingsGiveTwoEmptyLists(): void {
		$this->assertSame(['features' => [], 'roadmap' => []], RoadmapSettings::normalize([]));
	}

	public function testEntriesAreTrimmedAndARoadmapItemWithoutStatusIsPlanned(): void {
		$settings = RoadmapSettings::normalize([
			'features' => [['title' => ' Export ', 'description' => 'Rows as CSV']],
			'roadmap' => [['title' => 'Map page'], ['title' => 'Reports', 'status' => 'inProgress']],
		]);

		$this->assertSame([['title' => 'Export', 'description' => 'Rows as CSV']], $settings['features']);
		$this->assertSame(['planned', 'inProgress'], array_column($settings['roadmap'], 'status'));
		$this->assertSame('', $settings['roadmap'][0]['description']);
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function invalidSettings(): array {
		return [
			'a list instead of an object' => [[['title' => 'x']]],
			'a text instead of a list' => [['features' => 'Export']],
			'an entry without a title' => [['features' => [['description' => 'x']]]],
			'an empty title' => [['roadmap' => [['title' => '   ']]]],
			'an unknown status' => [['roadmap' => [['title' => 'x', 'status' => 'later']]]],
			'a description that is not text' => [['features' => [['title' => 'x', 'description' => 5]]]],
			'a description that is too long' => [['features' => [['title' => 'x', 'description' => str_repeat('a', RoadmapSettings::DESCRIPTION_MAX_LENGTH + 1)]]]],
			'too many entries' => [['features' => array_fill(0, RoadmapSettings::MAX_ENTRIES + 1, ['title' => 'x'])]],
			'not an array' => ['features'],
		];
	}

	#[DataProvider('invalidSettings')]
	public function testInvalidSettingsAreRefused(mixed $settings): void {
		$this->expectException(BadRequestError::class);
		RoadmapSettings::normalize($settings);
	}
}
