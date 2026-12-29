<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Service\ApplicationTemplateService;
use OCA\Tables\Service\ManifestValidator;
use PHPUnit\Framework\TestCase;

class ApplicationTemplateServiceTest extends TestCase {
	private ?string $temporary = null;

	protected function tearDown(): void {
		if ($this->temporary !== null) {
			exec('rm -r ' . escapeshellarg($this->temporary));
		}
	}

	public function testThreeExampleApplicationsShipSortedByName(): void {
		$templates = (new ApplicationTemplateService())->list();

		$this->assertSame(['asset-management', 'case-management', 'meeting-actions'], array_column($templates, 'slug'));
		$this->assertSame(['Asset management', 'Case management', 'Meeting actions'], array_column($templates, 'name'));
		$this->assertSame(['case-types', 'cases'], $templates[1]['tables']);
		$this->assertNotSame('', $templates[0]['description']);
	}

	/**
	 * @dataProvider shippedSlugs
	 */
	public function testEveryShippedTemplateIsAValidManifest(string $slug): void {
		$schema = json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/lib/Manifest/application-manifest.v1.schema.json'), true);

		$manifest = (new ApplicationTemplateService())->manifest($slug);

		$this->assertSame([], (new ManifestValidator())->validate($manifest, $schema));
		$this->assertSame($slug, $manifest['application']['slug']);
	}

	/** @return array<string, array{0: string}> */
	public static function shippedSlugs(): array {
		return ['asset management' => ['asset-management'], 'case management' => ['case-management'], 'meeting actions' => ['meeting-actions']];
	}

	public function testATemplateWithRowsCarriesThemByTable(): void {
		$manifest = (new ApplicationTemplateService())->manifest('case-management');

		$this->assertSame(['case-types'], array_keys($manifest['rows']));
		$this->assertSame(['Complaint', 'Permit request'], array_map(static fn (array $row): string => $row['cells']['name'], $manifest['rows']['case-types']));
		$this->assertSame(['case-types', 'cases'], array_column($manifest['tables'], 'slug'));
	}

	public function testATemplateWithoutRowsHasNoRowsKey(): void {
		$this->assertArrayNotHasKey('rows', (new ApplicationTemplateService())->manifest('meeting-actions'));
	}

	/**
	 * @dataProvider unknownSlugs
	 */
	public function testAnUnknownOrUnsafeSlugIsNotFound(string $slug): void {
		$this->expectException(NotFoundError::class);
		(new ApplicationTemplateService())->manifest($slug);
	}

	/** @return array<string, array{0: string}> */
	public static function unknownSlugs(): array {
		return ['unknown' => ['nope'], 'parent' => ['../applications'], 'empty' => ['']];
	}

	public function testATemplateWhoseTableFileIsMissingIsRefused(): void {
		$this->temporary = sys_get_temp_dir() . '/tables-templates-' . bin2hex(random_bytes(4));
		mkdir($this->temporary . '/broken', 0777, true);
		file_put_contents($this->temporary . '/broken/application.json', '{"application":{"name":"Broken"},"tables":["gone"]}');

		$service = new ApplicationTemplateService($this->temporary);
		$this->assertSame('Broken', $service->list()[0]['name']);
		$this->expectException(BadRequestError::class);
		$service->manifest('broken');
	}
}
