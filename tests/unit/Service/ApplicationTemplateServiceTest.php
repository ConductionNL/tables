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

	/**
	 * @dataProvider shippedSlugs
	 */
	public function testEveryShippedRowHasAUuidV7(string $slug): void {
		$this->addToAssertionCount(1);
		foreach ((new ApplicationTemplateService())->manifest($slug)['rows'] ?? [] as $rows) {
			foreach ($rows as $row) {
				$this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $row['uuid']);
			}
		}
	}

	public function testEveryCreateGivesTheRowsNewUuidsAndCellsFollowThem(): void {
		$this->temporary = sys_get_temp_dir() . '/tables-templates-' . bin2hex(random_bytes(4));
		mkdir($this->temporary . '/linked/tables', 0777, true);
		mkdir($this->temporary . '/linked/rows');
		file_put_contents($this->temporary . '/linked/application.json', '{"application":{"name":"Linked"},"tables":["a","b"]}');
		file_put_contents($this->temporary . '/linked/tables/a.json', '{"slug":"a"}');
		file_put_contents($this->temporary . '/linked/tables/b.json', '{"slug":"b"}');
		file_put_contents($this->temporary . '/linked/rows/a.json', '[{"uuid":"old-a","cells":{"name":"A"}}]');
		file_put_contents($this->temporary . '/linked/rows/b.json', '[{"uuid":"old-b","cells":{"link":"old-a","note":"old-x"}}]');
		$service = new ApplicationTemplateService($this->temporary);

		$first = $service->manifest('linked')['rows'];
		$second = $service->manifest('linked')['rows'];

		$this->assertNotSame('old-a', $first['a'][0]['uuid']);
		$this->assertNotSame($first['a'][0]['uuid'], $second['a'][0]['uuid']);
		$this->assertSame($first['a'][0]['uuid'], $first['b'][0]['cells']['link']);
		$this->assertSame('old-x', $first['b'][0]['cells']['note']);
		$this->assertSame('A', $first['a'][0]['cells']['name']);
	}

	public function testATemplateWithoutRowsHasNoRowsKey(): void {
		$this->temporary = sys_get_temp_dir() . '/tables-templates-' . bin2hex(random_bytes(4));
		mkdir($this->temporary . '/empty/tables', 0777, true);
		file_put_contents($this->temporary . '/empty/application.json', '{"application":{"name":"Empty"},"tables":["a"]}');
		file_put_contents($this->temporary . '/empty/tables/a.json', '{"slug":"a"}');

		$this->assertArrayNotHasKey('rows', (new ApplicationTemplateService($this->temporary))->manifest('empty'));
	}

	public function testTheMeetingExampleHasRowsInEveryTableAndAHomePageWithContent(): void {
		$manifest = (new ApplicationTemplateService())->manifest('meeting-actions');

		foreach ($manifest['tables'] as $table) {
			$this->assertNotEmpty($manifest['rows'][$table['slug']] ?? [], $table['slug'] . ' has example rows');
		}
		$home = array_values(array_filter($manifest['pages'], static fn (array $page): bool => $page['type'] === 'startpage'));
		$this->assertCount(1, $home);
		$this->assertNotEmpty($home[0]['widgets']);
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
