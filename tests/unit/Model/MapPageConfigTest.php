<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Model;

use OCA\Tables\Db\Page;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Model\FilesPageConfig;
use OCA\Tables\Model\MapPageConfig;
use OCA\Tables\Model\PageConfigInput;
use PHPUnit\Framework\TestCase;

class MapPageConfigTest extends TestCase {
	public function testASourceAndMapSettingsAreKept(): void {
		$config = MapPageConfig::fromInputArray(['nodeRelId' => 12, 'map' => ['geometry' => 'points']]);

		$this->assertSame(['nodeRelId' => 12, 'map' => ['geometry' => 'points']], $config->toArray());
		$this->assertSame(Page::TYPE_MAP, $config->pageType());
	}

	public function testNoSourceIsTheEmptyConfig(): void {
		$this->assertSame(['nodeRelId' => null, 'map' => []], MapPageConfig::fromInputArray(['nodeRelId' => null])->toArray());
		$this->assertSame(['nodeRelId' => null, 'map' => []], MapPageConfig::empty()->toArray());
	}

	public function testAnythingButASourceAndAnObjectOfSettingsIsRefused(): void {
		foreach ([
			'no array' => 'map',
			'no source key' => ['map' => []],
			'a string source' => ['nodeRelId' => '12'],
			'zero' => ['nodeRelId' => 0],
			'a list of settings' => ['nodeRelId' => 1, 'map' => ['a', 'b']],
			'settings that are text' => ['nodeRelId' => 1, 'map' => 'points'],
			'an extra key' => ['nodeRelId' => 1, 'fileId' => 4],
		] as $case => $input) {
			try {
				MapPageConfig::fromInputArray($input);
				$this->fail($case . ' was accepted.');
			} catch (BadRequestError $e) {
				$this->assertStringStartsWith('The config of a map page is {nodeRelId, map}', $e->getMessage(), $case);
			}
		}
	}

	public function testStoredConfigThatIsNotMapConfigReadsAsNull(): void {
		$this->assertNull(MapPageConfig::fromStored(null));
		$this->assertNull(MapPageConfig::fromStored(['groups' => []]));
		$this->assertSame(7, MapPageConfig::fromStored(['nodeRelId' => 7, 'map' => []])?->nodeRelId);
	}

	public function testTheSourceAndTheSettingsCanBeReplacedWithoutChangingTheOriginal(): void {
		$config = MapPageConfig::fromInputArray(['nodeRelId' => 3, 'map' => ['geometry' => 'points']]);

		$this->assertSame(['nodeRelId' => 9, 'map' => ['geometry' => 'points']], $config->withNodeRelId(9)->toArray());
		$this->assertSame(['nodeRelId' => null, 'map' => ['geometry' => 'points']], $config->withNodeRelId(null)->toArray());
		$this->assertSame(['nodeRelId' => 3, 'map' => ['geometry' => 'geojson']], $config->withMap(['geometry' => 'geojson'])->toArray());
		$this->assertSame(3, $config->nodeRelId);
	}

	public function testTheRouteInputIsReadAsTheConfigOfThePageType(): void {
		$this->assertInstanceOf(MapPageConfig::class, PageConfigInput::forType(Page::TYPE_MAP, ['nodeRelId' => 5]));
		$this->assertInstanceOf(MapPageConfig::class, PageConfigInput::byShape(['nodeRelId' => null, 'map' => []]));
		$this->assertInstanceOf(FilesPageConfig::class, PageConfigInput::byShape(['fileId' => 1]));
	}
}
