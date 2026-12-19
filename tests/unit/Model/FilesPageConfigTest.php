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
use OCA\Tables\Model\LinksPageConfig;
use OCA\Tables\Model\PageConfigInput;
use PHPUnit\Framework\TestCase;

class FilesPageConfigTest extends TestCase {
	public function testAFolderIsNamedByItsFileId(): void {
		$config = FilesPageConfig::fromInputArray(['fileId' => 412]);

		$this->assertSame(['fileId' => 412], $config->toArray());
		$this->assertSame(Page::TYPE_FILES, $config->pageType());
	}

	public function testNoFolderIsAllowedAndIsTheEmptyConfig(): void {
		$this->assertSame(['fileId' => null], FilesPageConfig::fromInputArray(['fileId' => null])->toArray());
		$this->assertSame(['fileId' => null], FilesPageConfig::empty()->toArray());
	}

	public function testAnythingButOnePositiveIntegerFileIdIsRefused(): void {
		foreach ([
			'no array' => 'folder',
			'no fileId' => [],
			'a path' => ['fileId' => '/Documents'],
			'a numeric string' => ['fileId' => '412'],
			'zero' => ['fileId' => 0],
			'negative' => ['fileId' => -3],
			'an extra key' => ['fileId' => 412, 'path' => '/Documents'],
		] as $case => $input) {
			try {
				FilesPageConfig::fromInputArray($input);
				$this->fail($case . ' was accepted.');
			} catch (BadRequestError $e) {
				$this->assertStringStartsWith('The config of a files page is {fileId}', $e->getMessage(), $case);
			}
		}
	}

	public function testTheRouteInputIsReadAsTheConfigOfThePageType(): void {
		$this->assertInstanceOf(FilesPageConfig::class, PageConfigInput::forType(Page::TYPE_FILES, ['fileId' => 412]));
		$this->assertInstanceOf(LinksPageConfig::class, PageConfigInput::forType(Page::TYPE_LINKS, ['groups' => []]));
		$this->assertInstanceOf(LinksPageConfig::class, PageConfigInput::forType(Page::TYPE_GRID, ['groups' => []]));
		$this->assertInstanceOf(FilesPageConfig::class, PageConfigInput::byShape(['fileId' => null]));
		$this->assertInstanceOf(LinksPageConfig::class, PageConfigInput::byShape(['groups' => []]));
	}
}
