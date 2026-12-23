<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Settings;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Settings\AdminSection;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

class AdminSectionTest extends TestCase {
	private AdminSection $section;

	protected function setUp(): void {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('imagePath')
			->with(Application::APP_ID, 'app-dark.svg')
			->willReturn('/apps/tables/img/app-dark.svg');

		$this->section = new AdminSection($l10n, $urlGenerator);
	}

	public function testSectionIsNamedAfterTheApp(): void {
		$this->assertSame(Application::APP_ID, $this->section->getID());
		$this->assertSame('Tables', $this->section->getName());
	}

	public function testSectionShowsTheAppIcon(): void {
		$this->assertSame('/apps/tables/img/app-dark.svg', $this->section->getIcon());
	}
}
