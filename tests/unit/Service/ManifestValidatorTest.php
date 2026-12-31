<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Service\ManifestService;
use OCA\Tables\Service\ManifestValidator;
use PHPUnit\Framework\TestCase;

class ManifestValidatorTest extends TestCase {
	private const FIXTURE = __DIR__ . '/../res/manifest/example-application.json';

	private ManifestValidator $validator;
	/** @var array<string, mixed> */
	private array $schema;
	/** @var array<string, mixed> */
	private array $fixture;

	protected function setUp(): void {
		$this->validator = new ManifestValidator();
		$this->schema = json_decode((string)file_get_contents(ManifestService::SCHEMA_FILE), true, 512, JSON_THROW_ON_ERROR);
		$this->fixture = json_decode((string)file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);
	}

	public function testTheExampleIsValid(): void {
		$this->assertSame([], $this->validator->validate($this->fixture, $this->schema));
	}

	public function testAFileColumnIsValid(): void {
		$this->fixture['tables'][0]['columns'][] = ['technicalName' => 'plan', 'title' => 'Plan', 'type' => 'file', 'subtype' => '', 'mandatory' => false, 'description' => '', 'settings' => []];

		$this->assertSame([], $this->validator->validate($this->fixture, $this->schema));
	}

	public function testAJsonColumnWithItsSchemaIsValid(): void {
		$this->fixture['tables'][0]['columns'][] = ['technicalName' => 'specs', 'title' => 'Specs', 'type' => 'json', 'subtype' => '', 'mandatory' => false, 'description' => '', 'settings' => ['jsonSchema' => ['type' => 'object', 'required' => ['size']]]];

		$this->assertSame([], $this->validator->validate($this->fixture, $this->schema));
	}

	public function testAnUnknownColumnTypeIsRefused(): void {
		$this->fixture['tables'][0]['columns'][0]['type'] = 'spreadsheet';

		$this->assertSame(['/tables/0/columns/0/type: must be one of ["text","number","selection","datetime","usergroup","relation","tag","file","json"]'], $this->validator->validate($this->fixture, $this->schema));
	}

	public function testAWrongFormatVersionIsRefused(): void {
		$this->fixture['formatVersion'] = 2;

		$this->assertSame(['/formatVersion: must be 1'], $this->validator->validate($this->fixture, $this->schema));
	}

	public function testADatabaseIdInPlaceOfASlugIsRefused(): void {
		$this->fixture['nodes'][0]['table'] = 100;

		$this->assertSame(['/nodes/0/table: expected string, got integer'], $this->validator->validate($this->fixture, $this->schema));
	}

	public function testAnUnknownKeyIsRefused(): void {
		$this->fixture['tables'][0]['columns'][0]['id'] = 1000;

		$this->assertSame(['/tables/0/columns/0/id: not allowed'], $this->validator->validate($this->fixture, $this->schema));
	}

	public function testAMissingKeyAndABadSlugAreBothReported(): void {
		unset($this->fixture['menu']);
		$this->fixture['application']['slug'] = 'Projects CRM';

		$this->assertSame([
			'/: missing menu',
			'/application/slug: does not match ^[a-z][a-z0-9_-]*$',
		], $this->validator->validate($this->fixture, $this->schema));
	}

	public function testAMenuTargetMustBeOneKnownShape(): void {
		$this->fixture['menu'][0]['target'] = ['page' => 'home', 'table' => 'projects'];

		$this->assertSame(['/menu/0/target: must match exactly one of 4 options, matches 0'], $this->validator->validate($this->fixture, $this->schema));
	}

	public function testAnEmptySettingsObjectIsAnObject(): void {
		$this->assertSame([], $this->validator->validate(['settings' => new \stdClass()], ['type' => 'object', 'properties' => ['settings' => ['type' => 'object']]]));
		$this->assertSame([], $this->validator->validate(['settings' => []], ['type' => 'object', 'properties' => ['settings' => ['type' => 'object']]]));
	}
}
