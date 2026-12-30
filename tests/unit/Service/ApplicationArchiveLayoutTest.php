<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Service\ApplicationArchiveLayout;
use PHPUnit\Framework\TestCase;

class ApplicationArchiveLayoutTest extends TestCase {
	private const MANIFEST = [
		'format' => 'nextcloud-tables-application',
		'formatVersion' => 1,
		'application' => ['slug' => 'office', 'name' => 'Project office'],
		'tables' => [['slug' => 'projects', 'columns' => []], ['slug' => 'tasks', 'columns' => []]],
		'dependencies' => [],
		'nodes' => [],
		'pages' => [['slug' => 'home']],
		'menu' => [['page' => 'home']],
		'links' => [],
	];

	public function testSplitWritesOneFilePerTableAndKeepsPagesApart(): void {
		$entries = ApplicationArchiveLayout::split(self::MANIFEST + ['rows' => ['projects' => []]]);

		$this->assertSame(['application.json', 'tables/projects.json', 'tables/tasks.json', 'pages.json'], array_keys($entries));
		$this->assertSame(['projects', 'tasks'], $entries['application.json']['tables']);
		$this->assertArrayNotHasKey('rows', $entries['application.json']);
		$this->assertArrayNotHasKey('pages', $entries['application.json']);
		$this->assertSame(['slug' => 'tasks', 'columns' => []], $entries['tables/tasks.json']);
		$this->assertSame(['pages' => [['slug' => 'home']], 'menu' => [['page' => 'home']]], $entries['pages.json']);
	}

	public function testJoinGivesTheManifestBack(): void {
		$entries = ApplicationArchiveLayout::split(self::MANIFEST);
		$tables = [
			'tasks' => $entries['tables/tasks.json'],
			'projects' => $entries['tables/projects.json'],
		];

		$manifest = ApplicationArchiveLayout::join($entries['application.json'], $tables, $entries['pages.json']);

		$this->assertEquals(self::MANIFEST, $manifest);
		$this->assertSame(['projects', 'tasks'], array_column($manifest['tables'], 'slug'));
	}

	public function testJoinWithoutPagesGivesEmptyPagesAndMenu(): void {
		$manifest = ApplicationArchiveLayout::join(['formatVersion' => 1, 'tables' => []], [], null);

		$this->assertSame(['formatVersion' => 1, 'tables' => [], 'pages' => [], 'menu' => []], $manifest);
	}

	public function testJoinRefusesAListedTableWithoutItsFile(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('no table file for: tasks');
		ApplicationArchiveLayout::join(['tables' => ['tasks']], [], null);
	}

	public function testJoinRefusesATableFileThatIsNotListed(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('does not list: extra');
		ApplicationArchiveLayout::join(['tables' => []], ['extra' => ['slug' => 'extra']], null);
	}

	public function testTableFileSlugAcceptsOnlyTablesSlugJson(): void {
		$this->assertSame('tasks', ApplicationArchiveLayout::tableFileSlug('tables/tasks.json'));
		$this->assertNull(ApplicationArchiveLayout::tableFileSlug('tables/../x.json'));
		$this->assertNull(ApplicationArchiveLayout::tableFileSlug('tables/a/b.json'));
		$this->assertNull(ApplicationArchiveLayout::tableFileSlug('rows/tasks.json'));
	}

	public function testOnlyTheLogoAndLicenceAreAttachments(): void {
		$this->assertTrue(ApplicationArchiveLayout::isAttachment('LICENSE'));
		$this->assertTrue(ApplicationArchiveLayout::isAttachment('logo.svg'));
		$this->assertTrue(ApplicationArchiveLayout::isAttachment('logo.png'));
		$this->assertFalse(ApplicationArchiveLayout::isAttachment('logo.php'));
		$this->assertFalse(ApplicationArchiveLayout::isAttachment('docs/LICENSE'));
	}

	public function testFileNameUsesTheOwnExtension(): void {
		$this->assertSame('project-office.tablesapp', ApplicationArchiveLayout::fileName('Project office!'));
		$this->assertSame('application.tablesapp', ApplicationArchiveLayout::fileName('***'));
	}
}
