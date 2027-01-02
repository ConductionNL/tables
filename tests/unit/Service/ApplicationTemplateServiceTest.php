<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Service\ApplicationTemplateService;
use OCA\Tables\Service\ManifestValidator;
use PHPUnit\Framework\Attributes\DataProvider;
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

	#[DataProvider('shippedSlugs')]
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

		$this->assertSame(['case-types', 'cases'], array_keys($manifest['rows']));
		$this->assertSame(['Complaint', 'Permit request'], array_map(static fn (array $row): string => $row['cells']['name'], $manifest['rows']['case-types']));
		$this->assertSame(['case-types', 'cases'], array_column($manifest['tables'], 'slug'));
	}

	public function testTheCaseExampleShipsCasesOfEveryTypeAndStatus(): void {
		$manifest = (new ApplicationTemplateService())->manifest('case-management');
		$typeUuids = array_column($manifest['rows']['case-types'], 'uuid');
		$cases = $manifest['rows']['cases'];

		$this->assertGreaterThanOrEqual(6, count($cases));
		foreach ($cases as $case) {
			$this->assertNotSame('', $case['cells']['title']);
			$this->assertContains($case['cells']['case_type'], $typeUuids, 'every case names a shipped case type');
			$this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $case['cells']['deadline']);
		}
		$this->assertEqualsCanonicalizing($typeUuids, array_values(array_unique(array_column(array_column($cases, 'cells'), 'case_type'))));

		$statusColumn = array_values(array_filter($manifest['tables'][1]['columns'], static fn (array $column): bool => $column['technicalName'] === 'status'))[0];
		$this->assertEqualsCanonicalizing(
			array_column($statusColumn['settings']['selectionOptions'], 'id'),
			array_values(array_unique(array_column(array_column($cases, 'cells'), 'status'))),
		);
	}

	#[DataProvider('shippedSlugs')]
	public function testEveryShippedRowHasAUuidV7(string $slug): void {
		$this->addToAssertionCount(1);
		foreach ((new ApplicationTemplateService())->manifest($slug)['rows'] ?? [] as $rows) {
			foreach ($rows as $row) {
				$this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $row['uuid']);
			}
		}
	}

	public function testTheAssetExampleShipsLocationsWithCoordinatesAndAMap(): void {
		$manifest = (new ApplicationTemplateService())->manifest('asset-management');
		$locations = array_values(array_filter($manifest['tables'], static fn (array $table): bool => $table['slug'] === 'locations'))[0];
		$geo = array_values(array_filter($locations['columns'], static fn (array $column): bool => in_array($column['technicalName'], ['latitude', 'longitude'], true)));

		$this->assertSame(['number', 'number'], array_column($geo, 'type'));
		$this->assertGreaterThanOrEqual(2, count($manifest['rows']['locations']));
		foreach ($manifest['rows']['locations'] as $row) {
			$this->assertGreaterThanOrEqual(-90, $row['cells']['latitude']);
			$this->assertLessThanOrEqual(90, $row['cells']['latitude']);
			$this->assertGreaterThanOrEqual(-180, $row['cells']['longitude']);
			$this->assertLessThanOrEqual(180, $row['cells']['longitude']);
		}

		$locationUuids = array_column($manifest['rows']['locations'], 'uuid');
		$this->assertGreaterThanOrEqual(6, count($manifest['rows']['assets']));
		foreach ($manifest['rows']['assets'] as $asset) {
			$this->assertContains($asset['cells']['location'], $locationUuids, 'every asset stands at a shipped location');
			$this->assertGreaterThan(0, $asset['cells']['value']);
		}

		$maps = array_values(array_filter($manifest['pages'][0]['widgets'], static fn (array $widget): bool => $widget['type'] === 'map'));
		$this->assertCount(1, $maps);
		$this->assertSame(['table' => 'locations'], $maps[0]['source']);
		$this->assertSame('latitude', $maps[0]['settings']['latitudeField']);
		$this->assertSame('longitude', $maps[0]['settings']['longitudeField']);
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

	public function testNamedSetsTheApplicationNameAndKeepsTheTemplateNameWhenEmpty(): void {
		$manifest = ['application' => ['slug' => 'case-management', 'name' => 'Case management'], 'tables' => []];

		$this->assertSame('Complaints', ApplicationTemplateService::named($manifest, ' Complaints ')['application']['name']);
		$this->assertSame('case-management', ApplicationTemplateService::named($manifest, 'Complaints')['application']['slug']);
		$this->assertSame($manifest, ApplicationTemplateService::named($manifest, '   '));
		$this->assertSame($manifest, ApplicationTemplateService::named($manifest, null));
		$this->assertSame(ApplicationTemplateService::MAX_NAME_LENGTH, mb_strlen(ApplicationTemplateService::named($manifest, str_repeat('é', 300))['application']['name']));
	}

	public function testATemplateWithoutRowsHasNoRowsKey(): void {
		$this->temporary = sys_get_temp_dir() . '/tables-templates-' . bin2hex(random_bytes(4));
		mkdir($this->temporary . '/empty/tables', 0777, true);
		file_put_contents($this->temporary . '/empty/application.json', '{"application":{"name":"Empty"},"tables":["a"]}');
		file_put_contents($this->temporary . '/empty/tables/a.json', '{"slug":"a"}');

		$this->assertArrayNotHasKey('rows', (new ApplicationTemplateService($this->temporary))->manifest('empty'));
	}

	#[DataProvider('shippedSlugs')]
	public function testEveryShippedTemplateHasRowsInEveryTableAndAHomePageWithContent(string $slug): void {
		$manifest = (new ApplicationTemplateService())->manifest($slug);

		foreach ($manifest['tables'] as $table) {
			$this->assertNotEmpty($manifest['rows'][$table['slug']] ?? [], $table['slug'] . ' has example rows');
		}
		$home = array_values(array_filter($manifest['pages'], static fn (array $page): bool => $page['type'] === 'startpage'));
		$this->assertCount(1, $home);
		$this->assertNotEmpty($home[0]['widgets']);
	}

	public function testTheAssetCardsShowThePhotoColumn(): void {
		$manifest = (new ApplicationTemplateService())->manifest('asset-management');
		$assets = array_values(array_filter($manifest['tables'], static fn (array $table): bool => $table['slug'] === 'assets'))[0];
		$photo = array_column($assets['columns'], null, 'technicalName')['photo'];
		$cards = array_values(array_filter($manifest['pages'][0]['widgets'], static fn (array $widget): bool => $widget['type'] === 'cardgrid'));

		$this->assertCount(1, $cards);
		$this->assertSame('photo', $cards[0]['settings']['imageField']);
		$this->assertSame(Column::TYPE_FILE, $photo['type']);
	}

	public function testEveryExampleAssetHasAPhotoTheTemplateShips(): void {
		$service = new ApplicationTemplateService();
		$files = $service->files('asset-management');
		$assets = $service->manifest('asset-management')['rows']['assets'];

		$this->assertNotEmpty($assets);
		foreach ($assets as $asset) {
			$photo = $asset['cells']['photo'] ?? null;
			$this->assertIsString($photo, $asset['cells']['name'] . ' has a photo');
			$this->assertArrayHasKey($photo, $files, $photo . ' ships with the template');
			$this->assertStringStartsWith("\x89PNG", $files[$photo], $photo . ' is a PNG image');
		}
	}

	public function testATemplateWithoutAFilesFolderShipsNoFiles(): void {
		$this->assertSame([], (new ApplicationTemplateService())->files('case-management'));
	}

	public function testTemplateFilesAreKeyedByThePathAFileCellNames(): void {
		$this->temporary = sys_get_temp_dir() . '/tables-templates-' . bin2hex(random_bytes(4));
		mkdir($this->temporary . '/withfiles/files/photos', 0777, true);
		file_put_contents($this->temporary . '/withfiles/application.json', '{"application":{"name":"With files"},"tables":[]}');
		file_put_contents($this->temporary . '/withfiles/files/photos/b.png', 'B');
		file_put_contents($this->temporary . '/withfiles/files/a.txt', 'A');

		$this->assertSame(
			['files/a.txt' => 'A', 'files/photos/b.png' => 'B'],
			(new ApplicationTemplateService($this->temporary))->files('withfiles')
		);
	}

	public function testTheFilesOfAnUnknownTemplateAreNotFound(): void {
		$this->expectException(NotFoundError::class);
		(new ApplicationTemplateService())->files('../applications');
	}

	public function testCaseManagementHasAViewOfTheViewersOwnDepartments(): void {
		$manifest = (new ApplicationTemplateService())->manifest('case-management');
		$cases = array_values(array_filter($manifest['tables'], static fn (array $table): bool => $table['slug'] === 'cases'))[0];
		$department = array_column($cases['columns'], null, 'technicalName')['department'];

		$this->assertSame(['my_department'], array_column($cases['views'], 'technicalName'));
		// "contains @me" on a group column matches every group of the viewer; "is-equal @me" would match the user only.
		$this->assertSame([[['column' => 'department', 'operator' => 'contains', 'value' => '@me']]], $cases['views'][0]['filter']);
		$this->assertTrue($department['settings']['usergroupSelectGroups']);
		$this->assertContains(['table' => 'cases', 'view' => 'my_department'], array_column($manifest['menu'], 'target'));
	}

	public function testCaseManagementHasAnIntakeFormThePublicMayFillIn(): void {
		$manifest = (new ApplicationTemplateService())->manifest('case-management');
		$cases = array_values(array_filter($manifest['tables'], static fn (array $table): bool => $table['slug'] === 'cases'))[0];
		$columns = array_column($cases['columns'], null, 'technicalName');
		$report = array_values(array_filter($manifest['pages'], static fn (array $page): bool => $page['slug'] === 'report_a_case'))[0];

		$this->assertSame('form', $report['type']);
		$this->assertSame(['table' => 'cases'], $report['source']);
		$this->assertSame('confirm', $report['form']['afterSubmit']);
		$formColumns = array_merge(...array_column($report['form']['steps'], 'columns'));
		$this->assertSame(['title', 'description', 'reporter_email'], $formColumns);
		foreach ($formColumns as $name) {
			$column = $columns[$name];
			$this->assertNotContains($column['type'], [Column::TYPE_RELATION, Column::TYPE_USERGROUP], $name . ' can be on a public form');
			$this->assertFalse($column['type'] === Column::TYPE_TEXT && $column['subtype'] === Column::SUBTYPE_TEXT_LINK, $name . ' is no link');
		}
		$this->assertContains('report_a_case', array_filter(array_map(static fn (array $item): ?string => $item['target']['page'] ?? null, $manifest['menu'])));
	}

	#[DataProvider('unknownSlugs')]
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
