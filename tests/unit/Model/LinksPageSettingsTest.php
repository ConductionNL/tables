<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Model;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Model\LinksPageSettings;
use PHPUnit\Framework\TestCase;

class LinksPageSettingsTest extends TestCase {
	public function testCardsAreTrimmedAndTheirPagesListedOnce(): void {
		$settings = LinksPageSettings::fromInputArray(['groups' => [
			['caption' => ' Work ', 'cards' => [
				['label' => ' Cases ', 'page' => 'cases', 'icon' => 'star', 'description' => ''],
				['label' => 'Reports', 'page' => 'reports'],
			]],
			['cards' => [['label' => 'Cases again', 'page' => 'cases']]],
		]]);

		$this->assertSame(['groups' => [
			['caption' => 'Work', 'cards' => [
				['label' => 'Cases', 'description' => null, 'icon' => 'star', 'page' => 'cases'],
				['label' => 'Reports', 'description' => null, 'icon' => null, 'page' => 'reports'],
			]],
			['caption' => null, 'cards' => [['label' => 'Cases again', 'description' => null, 'icon' => null, 'page' => 'cases']]],
		]], $settings->toArray());
		$this->assertSame(['cases', 'reports'], $settings->pageSlugs());
	}

	public function testNoGroupsIsAPageWithoutCards(): void {
		$settings = LinksPageSettings::fromInputArray(['groups' => []]);

		$this->assertSame(['groups' => []], $settings->toArray());
		$this->assertSame([], $settings->pageSlugs());
	}

	public static function invalidSettings(): array {
		return [
			'not an object' => ['cards', 'The settings of a links page are'],
			'no groups' => [['cards' => []], 'The settings of a links page are'],
			'groups as an object' => [['groups' => ['a' => ['cards' => []]]], 'The settings of a links page are'],
			'a group without cards' => [['groups' => [['caption' => 'Work']]], 'The settings of a links page are'],
			'a card that is a text' => [['groups' => [['cards' => ['cases']]]], 'The settings of a links page are'],
			'a card without a label' => [['groups' => [['cards' => [['page' => 'cases']]]]], 'The label of card 1 of group 1'],
			'a card with an empty label' => [['groups' => [['cards' => [['label' => ' ', 'page' => 'cases']]]]], 'The label of card 1 of group 1'],
			'a card without a page' => [['groups' => [['cards' => [['label' => 'Cases']]]]], 'The page of card 1 of group 1'],
			'a page that is no slug' => [['groups' => [['cards' => [['label' => 'Cases', 'page' => 'Cases!']]]]], 'The page of card 1 of group 1'],
			'a page id' => [['groups' => [['cards' => [['label' => 'Cases', 'page' => 4]]]]], 'The page of card 1 of group 1'],
			'an unknown icon' => [['groups' => [['cards' => [['label' => 'Cases', 'page' => 'cases', 'icon' => '<svg>']]]]], 'The icon of card 1 of group 1'],
			'too many groups' => [['groups' => array_fill(0, LinksPageSettings::MAX_GROUPS + 1, ['cards' => []])], 'at most ' . LinksPageSettings::MAX_GROUPS . ' groups'],
			'too many cards' => [['groups' => [['cards' => array_fill(0, LinksPageSettings::MAX_CARDS + 1, ['label' => 'A', 'page' => 'a'])]]], 'at most ' . LinksPageSettings::MAX_CARDS . ' cards'],
		];
	}

	/**
	 * @dataProvider invalidSettings
	 */
	public function testInvalidSettingsAreRefused(mixed $settings, string $message): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage($message);
		LinksPageSettings::fromInputArray($settings);
	}

	public function testWithoutPageDropsTheCardsToItAndKeepsTheGroups(): void {
		$settings = LinksPageSettings::fromInputArray(['groups' => [
			['caption' => 'Work', 'cards' => [['label' => 'Cases', 'page' => 'cases'], ['label' => 'Reports', 'page' => 'reports']]],
			['caption' => 'Old', 'cards' => [['label' => 'Cases', 'page' => 'cases']]],
		]]);

		$remaining = $settings->withoutPage('cases');

		$this->assertSame(['reports'], $remaining->pageSlugs());
		$this->assertSame(['Work', 'Old'], array_column($remaining->toArray()['groups'], 'caption'));
		$this->assertSame([], $remaining->toArray()['groups'][1]['cards']);
	}

	public function testRepointedFollowsRenamedPagesAndDropsCardsToMissingOnes(): void {
		$settings = LinksPageSettings::fromInputArray(['groups' => [
			['caption' => 'Work', 'cards' => [
				['label' => 'Cases', 'page' => 'cases'],
				['label' => 'Reports', 'page' => 'reports'],
				['label' => 'Gone', 'page' => 'archive'],
			]],
			['caption' => 'Old', 'cards' => [['label' => 'Gone', 'page' => 'archive']]],
		]]);

		$repointed = $settings->repointed(['cases' => 'cases_2', 'reports' => 'reports']);

		$this->assertSame(['cases_2', 'reports'], $repointed->pageSlugs());
		$this->assertSame(['Cases', 'Reports'], array_column($repointed->toArray()['groups'][0]['cards'], 'label'));
		$this->assertSame(['Work', 'Old'], array_column($repointed->toArray()['groups'], 'caption'));
		$this->assertSame([], $repointed->toArray()['groups'][1]['cards']);
		$this->assertSame(['cases', 'reports', 'archive'], $settings->pageSlugs(), 'the original settings are not changed');
	}

	public function testRepointedWithEveryPageKeptChangesNothing(): void {
		$settings = LinksPageSettings::fromInputArray(['groups' => [
			['caption' => 'Work', 'cards' => [['label' => 'Cases', 'page' => 'cases']]],
		]]);

		$this->assertSame($settings->toArray(), $settings->repointed(['cases' => 'cases'])->toArray());
	}

	public function testStoredSettingsThatAreNotLinksSettingsReadAsNull(): void {
		$this->assertSame(['groups' => []], LinksPageSettings::fromStored(null)?->toArray());
		$this->assertNull(LinksPageSettings::fromStored(['groups' => 'all']));
	}
}
