<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\AppTemplate;
use OCA\Tables\Db\AppTemplateMapper;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Who may list, use and delete a template is decided by the mapper's queries, so they run
 * against the database here.
 */
class AppTemplateMapperTest extends DatabaseTestCase {
	private AppTemplateMapper $mapper;

	protected function setUp(): void {
		parent::setUp();
		$this->mapper = new AppTemplateMapper($this->connectionAdapter);
	}

	protected function tearDown(): void {
		$this->mapper->deleteByOwner('template-mapper-alice');
		parent::tearDown();
	}

	private function template(string $ownerId, bool $instanceWide): int {
		$template = new AppTemplate();
		$template->setName('Cases of ' . $ownerId);
		$template->setOwnerId($ownerId);
		$template->setCreatedAt(1766130000);
		$template->setManifestArray(['tables' => []]);
		$template->setInstanceWide($instanceWide);
		return $this->mapper->insert($template)->getId();
	}

	public function testAUserListsAndUsesTheirOwnTemplatesAndTheInstanceWideOnesOnly(): void {
		$private = $this->template('template-mapper-alice', false);
		$shared = $this->template('template-mapper-alice', true);

		$listed = array_map(static fn (AppTemplate $template): int => $template->getId(), $this->mapper->findUsable('template-mapper-bob'));
		$this->assertContains($shared, $listed);
		$this->assertNotContains($private, $listed);
		$this->assertEqualsCanonicalizing([$private, $shared], array_values(array_intersect([$private, $shared], array_map(static fn (AppTemplate $template): int => $template->getId(), $this->mapper->findUsable('template-mapper-alice')))));

		$this->assertSame($shared, $this->mapper->findUsableById($shared, 'template-mapper-bob')->getId());
		$this->assertSame($private, $this->mapper->findUsableById($private, 'template-mapper-alice')->getId());
		$this->expectException(DoesNotExistException::class);
		$this->mapper->findUsableById($private, 'template-mapper-bob');
	}

	public function testOnlyTheOwnerFindsATemplateToDelete(): void {
		$shared = $this->template('template-mapper-alice', true);

		$this->assertSame($shared, $this->mapper->findOwned($shared, 'template-mapper-alice')->getId());
		$this->expectException(DoesNotExistException::class);
		$this->mapper->findOwned($shared, 'template-mapper-bob');
	}
}
