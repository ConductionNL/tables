<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Service\BuildiqManifestConverter;
use OCA\Tables\Service\ManifestService;
use OCA\Tables\Service\ManifestValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BuildiqManifestConverterTest extends TestCase {
	private const FIXTURE = __DIR__ . '/../res/manifest/buildiq-example-package.json';

	/** @return array{manifest: array<string, mixed>, dropped: list<array{path: string, reason: string}>} */
	private function convertFixture(): array {
		return (new BuildiqManifestConverter())->convert(json_decode((string)file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR));
	}

	/** @return array<string, array<string, mixed>> columns by technical name */
	private static function columns(array $manifest, string $table): array {
		foreach ($manifest['tables'] as $candidate) {
			if ($candidate['slug'] === $table) {
				return array_column($candidate['columns'], null, 'technicalName');
			}
		}
		self::fail('no table ' . $table);
	}

	public function testTheExamplePackageBecomesAValidTablesManifest(): void {
		$manifest = $this->convertFixture()['manifest'];
		$schema = json_decode((string)file_get_contents(ManifestService::SCHEMA_FILE), true, 512, JSON_THROW_ON_ERROR);

		$this->assertSame([], (new ManifestValidator())->validate(json_decode((string)json_encode($manifest), true), $schema));
		$this->assertSame(['slug' => 'permit_desk', 'name' => 'Permit desk', 'icon' => 'star', 'description' => 'Tracks permit requests and their applicants'], $manifest['application']);
		$this->assertSame(['applicants', 'permit_requests'], array_column($manifest['tables'], 'slug'));
		$this->assertSame(['name', 'email', 'website'], array_column($manifest['tables'][0]['columns'], 'technicalName'));
	}

	public function testEachPropertyTypeMapsOntoItsColumnType(): void {
		$columns = self::columns($this->convertFixture()['manifest'], 'permit_requests');

		$types = array_map(static fn (array $column): string => $column['type'] . ':' . $column['subtype'], $columns);
		$this->assertSame([
			'subject' => 'text:line',
			'applicant' => 'relation:',
			'status' => 'selection:',
			'fee' => 'number:',
			'pages' => 'number:',
			'urgent' => 'selection:check',
			'submitted' => 'datetime:',
			'decision_date' => 'datetime:date',
			'notes' => 'text:rich',
			'channels' => 'selection:multi',
		], $types);
		$this->assertSame(['type' => 'table', 'target' => ['table' => 'applicants'], 'labelColumn' => 'name'], $columns['applicant']['relation']);
		$this->assertSame(0, $columns['pages']['settings']->numberDecimals);
		$this->assertSame([['id' => 1, 'label' => 'new'], ['id' => 2, 'label' => 'in review'], ['id' => 3, 'label' => 'granted'], ['id' => 4, 'label' => 'refused']], $columns['status']['settings']->selectionOptions);
		$this->assertTrue($columns['subject']['mandatory']);
		$this->assertFalse($columns['fee']['mandatory']);
	}

	public function testFormatsAndLengthsNarrowTextColumns(): void {
		$columns = self::columns($this->convertFixture()['manifest'], 'applicants');

		$this->assertSame('link', $columns['website']['subtype']);
		$this->assertSame('line', $columns['email']['subtype']);
		$this->assertSame(120, $columns['name']['settings']->textMaxLength);
	}

	public function testTheImportReportsEverythingItDropped(): void {
		$dropped = array_column($this->convertFixture()['dropped'], 'reason', 'path');

		$this->assertSame([
			'schemas.Applicant.properties.email.format',
			'schemas.PermitRequest.properties.address',
			'schemas.PermitRequest.properties.documents',
			'schemas.PermitRequest.properties.supervisor',
			'app.icon',
			'manifest.pages.requests-detail',
			'manifest.pages.settings',
			'manifest.menu.settings',
			'manifest.dependencies',
			'manifest.flows',
		], array_keys($dropped));
		$this->assertStringContainsString('Employee', $dropped['schemas.PermitRequest.properties.supervisor']);
		$this->assertSame('the email format; Tables keeps the property as a text column without it', $dropped['schemas.Applicant.properties.email.format']);
		$this->assertSame('no icon given; the application gets the star icon', $dropped['app.icon']);
	}

	public function testAKnownIconIsKeptAndAnUnknownOneIsReported(): void {
		$package = ['app' => ['name' => 'Desk', 'icon' => 'folder'], 'schemas' => ['Thing' => ['properties' => ['name' => ['type' => 'string']]]]];

		$kept = (new BuildiqManifestConverter())->convert($package);
		$package['app']['icon'] = 'no-such-icon';
		$replaced = (new BuildiqManifestConverter())->convert($package);

		$this->assertSame('folder', $kept['manifest']['application']['icon']);
		$this->assertNotContains('app.icon', array_column($kept['dropped'], 'path'));
		$this->assertSame('star', $replaced['manifest']['application']['icon']);
		$this->assertSame(['app.icon' => 'the icon no-such-icon is not one Tables has; the application gets the star icon'], array_column(array_filter($replaced['dropped'], static fn (array $entry): bool => $entry['path'] === 'app.icon'), 'reason', 'path'));
	}

	public function testIndexPagesBecomeMenuItemsInMenuOrderAfterTheStartPage(): void {
		$manifest = $this->convertFixture()['manifest'];

		$this->assertSame([['page' => 'dashboard'], ['table' => 'permit_requests'], ['table' => 'applicants']], array_column($manifest['menu'], 'target'));
		$this->assertSame([null, 'Permit requests', 'Applicants'], array_column($manifest['menu'], 'title'));
		$this->assertSame(['dashboard'], array_column($manifest['pages'], 'slug'));
	}

	/** @return array<string, array{0: string}> */
	public static function namesWithoutLetters(): array {
		return ['empty' => [''], 'punctuation' => ['!!!'], 'Cyrillic' => ['Дела'], 'digits' => ['42'], 'default form' => ['application_7']];
	}

	#[DataProvider('namesWithoutLetters')]
	public function testANameThatGivesNoSlugNeverGivesTheSlugOfAnApplicationMadeWithoutOne(string $name): void {
		$package = json_decode((string)file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);
		$package['app']['name'] = $name;
		unset($package['app']['slug']);

		$slug = (new BuildiqManifestConverter())->convert($package)['manifest']['application']['slug'];

		$this->assertDoesNotMatchRegularExpression('/^application(_[0-9]+)?$/', $slug);
		$this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', $slug);
		$this->assertSame($slug, (new BuildiqManifestConverter())->convert($package)['manifest']['application']['slug'], 'the same package gets the same slug');
	}

	public function testNumberBoundsAndNumericOptionsAreKeptAndOtherRulesReported(): void {
		$result = (new BuildiqManifestConverter())->convert(['app' => ['name' => 'Survey', 'icon' => 'star'], 'schemas' => ['Answer' => ['properties' => [
			'prio' => ['type' => 'integer', 'enum' => [1, 2, 3]],
			'age' => ['type' => 'number', 'minimum' => 0, 'maximum' => 130],
			'code' => ['type' => 'string', 'pattern' => '^[A-Z]+$', 'x-widget' => 'code'],
		]]]]);
		$columns = self::columns($result['manifest'], 'answer');

		$this->assertSame(['selection', ''], [$columns['prio']['type'], $columns['prio']['subtype']]);
		$this->assertSame(['1', '2', '3'], array_column($columns['prio']['settings']->selectionOptions, 'label'));
		$this->assertEquals((object)['numberMin' => 0.0, 'numberMax' => 130.0], $columns['age']['settings']);
		$paths = array_column($result['dropped'], 'path');
		$this->assertContains('schemas.Answer.properties.code.pattern', $paths);
		$this->assertContains('schemas.Answer.properties.code.x-widget', $paths);
	}

	public function testATitleThatIsNoTextFallsBackToItsNameAndIsReported(): void {
		$result = (new BuildiqManifestConverter())->convert(['app' => ['name' => ['nl' => 'Zaken'], 'icon' => 'star'], 'schemas' => ['Case' => ['title' => ['nl' => 'Zaak'], 'properties' => [
			'name' => ['type' => 'string', 'title' => ''],
			'note' => ['type' => 'string', 'title' => str_repeat('é', 150)],
		]]]]);
		$manifest = $result['manifest'];
		$columns = self::columns($manifest, 'case');

		$this->assertSame('Imported application', $manifest['application']['name']);
		$this->assertSame('Case', $manifest['tables'][0]['title']);
		$this->assertSame('name', $columns['name']['title']);
		$this->assertLessThanOrEqual(200, strlen($columns['note']['title']));
		$this->assertTrue(mb_check_encoding($columns['note']['title'], 'UTF-8'));
		$paths = array_column($result['dropped'], 'path');
		foreach (['app.name', 'schemas.Case.title', 'schemas.Case.properties.name.title', 'schemas.Case.properties.note.title'] as $path) {
			$this->assertContains($path, $paths);
		}
	}

	/** @return array<string, array{0: mixed}> */
	public static function badMaxLengths(): array {
		return ['negative' => [-5], 'zero' => [0], 'text' => ['abc'], 'fraction' => [2.5]];
	}

	#[DataProvider('badMaxLengths')]
	public function testAMaxLengthThatIsNoWholeNumberAboveZeroIsReported(mixed $maxLength): void {
		$result = (new BuildiqManifestConverter())->convert(['app' => ['name' => 'X', 'icon' => 'star'], 'schemas' => ['Thing' => ['properties' => ['code' => ['type' => 'string', 'maxLength' => $maxLength]]]]]);

		$this->assertEquals((object)[], self::columns($result['manifest'], 'thing')['code']['settings']);
		$this->assertContains('schemas.Thing.properties.code.maxLength', array_column($result['dropped'], 'path'));
	}

	public function testAPackageWithoutSchemasIsRefused(): void {
		$this->expectException(BadRequestError::class);
		(new BuildiqManifestConverter())->convert(['app' => ['name' => 'Empty']]);
	}
}
