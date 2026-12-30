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
		$this->assertSame(['slug' => 'permit-desk', 'name' => 'Permit desk', 'icon' => 'star', 'description' => 'Tracks permit requests and their applicants'], $manifest['application']);
		$this->assertSame(['applicants', 'permit-requests'], array_column($manifest['tables'], 'slug'));
	}

	public function testEachPropertyTypeMapsOntoItsColumnType(): void {
		$columns = self::columns($this->convertFixture()['manifest'], 'permit-requests');

		$types = array_map(static fn (array $column): string => $column['type'] . ':' . $column['subtype'], $columns);
		$this->assertSame([
			'subject' => 'text:line',
			'applicant' => 'relation:',
			'status' => 'selection:',
			'fee' => 'number:',
			'pages' => 'number:',
			'urgent' => 'selection:check',
			'submitted' => 'datetime:',
			'decisiondate' => 'datetime:date',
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
			'schemas.PermitRequest.properties.address',
			'schemas.PermitRequest.properties.documents',
			'schemas.PermitRequest.properties.supervisor',
			'manifest.pages.requests-detail',
			'manifest.pages.settings',
			'manifest.menu.settings',
			'manifest.dependencies',
			'manifest.flows',
		], array_keys($dropped));
		$this->assertStringContainsString('Employee', $dropped['schemas.PermitRequest.properties.supervisor']);
	}

	public function testIndexPagesBecomeMenuItemsInMenuOrderAfterTheStartPage(): void {
		$manifest = $this->convertFixture()['manifest'];

		$this->assertSame([['page' => 'dashboard'], ['table' => 'permit-requests'], ['table' => 'applicants']], array_column($manifest['menu'], 'target'));
		$this->assertSame(['dashboard'], array_column($manifest['pages'], 'slug'));
	}

	public function testAPackageWithoutSchemasIsRefused(): void {
		$this->expectException(BadRequestError::class);
		(new BuildiqManifestConverter())->convert(['app' => ['name' => 'Empty']]);
	}
}
