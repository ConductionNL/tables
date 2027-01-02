<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Db\ApplicationSetting;
use OCA\Tables\Db\ApplicationSettingMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ApplicationSettingsServiceTest extends TestCase {
	private ApplicationSettingMapper&MockObject $mapper;
	private PermissionsService&MockObject $permissions;
	private \OCA\Tables\Db\ApplicationMapper&MockObject $applications;
	private ApplicationSettingsService $service;
	private bool $applicationExists = true;
	/** @var list<int> */
	private array $locked = [];

	protected function setUp(): void {
		parent::setUp();
		$this->mapper = $this->createMock(ApplicationSettingMapper::class);
		$this->permissions = $this->createMock(PermissionsService::class);
		$this->applications = $this->createMock(\OCA\Tables\Db\ApplicationMapper::class);
		$this->applications->method('lock')->willReturnCallback(function (int $contextId): bool {
			$this->locked[] = $contextId;
			return $this->applicationExists;
		});
		$db = $this->createMock(\OCP\IDBConnection::class);
		$this->service = new ApplicationSettingsService($this->mapper, $this->permissions, $this->applications, $db);
	}

	private function allow(bool $access, bool $manage): void {
		$this->permissions->method('canAccessContextById')->willReturn($access);
		$this->permissions->method('canManageContextById')->willReturn($manage);
	}

	private function stored(array $schema, array $values = []): ApplicationSetting {
		$setting = new ApplicationSetting();
		$setting->setId(7);
		$setting->setContextId(3);
		$setting->setSettingsSchema(json_encode($schema));
		$setting->setSettingValues(json_encode($values));
		return $setting;
	}

	private const SCHEMA = [
		'type' => 'object',
		'properties' => [
			'contact' => ['type' => 'string'],
			'defaultView' => ['type' => 'string', 'enum' => ['view_1', 'view_2']],
			'maxOpen' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
		],
		'required' => ['contact'],
	];

	public function testSettingsWithoutSchemaOrValuesAreEmptyObjectsInJson(): void {
		$this->allow(true, false);
		$this->mapper->method('findByContextId')->willReturn(null);

		$result = $this->service->get(3, 'reader');

		$this->assertSame('{"contextId":3,"schema":{},"values":{}}', json_encode($result));
	}

	public function testStoredEmptySettingsAreEmptyObjectsInJson(): void {
		$this->allow(true, false);
		$this->mapper->method('findByContextId')->willReturn($this->stored([], []));

		$this->assertSame('{"contextId":3,"schema":{},"values":{}}', json_encode($this->service->get(3, 'reader')));
	}

	public function testAnEmptyObjectInsideTheSchemaStaysAnObjectInJson(): void {
		$this->allow(true, false);
		$setting = new ApplicationSetting();
		$setting->setContextId(3);
		$setting->setSettingsSchema('{"type":"object","properties":{},"required":[]}');
		$setting->setSettingValues('{}');
		$this->mapper->method('findByContextId')->willReturn($setting);

		$this->assertSame('{"contextId":3,"schema":{"type":"object","properties":{},"required":[]},"values":{}}', json_encode($this->service->get(3, 'reader')));
		$this->assertSame('{"schema":{"type":"object","properties":{},"required":[]},"values":{}}', json_encode($this->service->exportObjects(3)));
	}

	public function testTheExportOfAnApplicationWithoutSettingsHoldsEmptyObjects(): void {
		$this->mapper->method('findByContextId')->willReturn(null);

		$this->assertSame('{"schema":{},"values":{}}', json_encode($this->service->exportObjects(3)));
	}

	public function testASchemaThatNoLongerFitsAStoredValueIsRefused(): void {
		$this->allow(true, true);
		$this->mapper->method('findByContextId')->willReturn($this->stored(self::SCHEMA, ['contact' => 'a@b.nl', 'defaultView' => 'view_2']));
		$this->mapper->expects($this->never())->method('update');
		$this->mapper->expects($this->never())->method('insert');
		$schema = self::SCHEMA;
		$schema['properties']['defaultView']['enum'] = ['view_1'];

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The schema does not fit the stored settings');
		$this->service->setSchema(3, $schema, 'owner');
	}

	public function testASchemaThatDropsAStoredSettingIsRefused(): void {
		$this->allow(true, true);
		$this->mapper->method('findByContextId')->willReturn($this->stored(self::SCHEMA, ['contact' => 'a@b.nl']));
		$schema = self::SCHEMA;
		unset($schema['properties']['contact']);
		$schema['required'] = [];

		$this->expectException(BadRequestError::class);
		$this->service->setSchema(3, $schema, 'owner');
	}

	public function testASchemaMayDeclareANewRequiredSettingBeforeItHasAValue(): void {
		$this->allow(true, true);
		$this->mapper->method('findByContextId')->willReturn($this->stored(self::SCHEMA, ['contact' => 'a@b.nl']));
		$this->mapper->method('update')->willReturnArgument(0);
		$schema = self::SCHEMA;
		$schema['properties']['region'] = ['type' => 'string'];
		$schema['required'] = ['contact', 'region'];

		$result = $this->service->setSchema(3, $schema, 'owner');

		$this->assertEquals((object)['contact' => 'a@b.nl'], $result['values']);
	}

	public function testAMemberReadsTheSettings(): void {
		$this->allow(true, false);
		$this->mapper->method('findByContextId')->willReturn($this->stored(self::SCHEMA, ['contact' => 'a@b.nl']));

		$result = $this->service->get(3, 'reader');

		$this->assertEquals((object)['contact' => 'a@b.nl'], $result['values']);
		$this->assertSame('object', $result['schema']->type);
	}

	public function testSomeoneWhoCannotOpenTheApplicationGetsNotFound(): void {
		$this->allow(false, false);
		$this->mapper->expects($this->never())->method('findByContextId');

		$this->expectException(NotFoundError::class);
		$this->service->get(3, 'stranger');
	}

	public function testAReaderCannotWriteValues(): void {
		$this->allow(true, false);
		$this->mapper->expects($this->never())->method('insert');
		$this->mapper->expects($this->never())->method('update');

		$this->expectException(PermissionError::class);
		$this->service->setValues(3, ['contact' => 'x'], 'reader');
	}

	public function testAReaderCannotWriteTheSchema(): void {
		$this->allow(true, false);
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(PermissionError::class);
		$this->service->setSchema(3, self::SCHEMA, 'reader');
	}

	public function testAStrangerWritingGetsNotFound(): void {
		$this->allow(false, false);

		$this->expectException(NotFoundError::class);
		$this->service->setValues(3, ['contact' => 'x'], 'stranger');
	}

	public function testAManagerStoresValuesThatMatchTheSchema(): void {
		$this->allow(true, true);
		$this->mapper->method('findByContextId')->willReturn($this->stored(self::SCHEMA));
		$this->mapper->expects($this->once())->method('update')->willReturnArgument(0);

		$result = $this->service->setValues(3, ['contact' => 'info@example.org', 'defaultView' => 'view_2'], 'manager');

		$this->assertSame('view_2', $result['values']->defaultView);
	}

	public function testAManagerCreatesTheFirstSchema(): void {
		$this->allow(true, true);
		$this->mapper->method('findByContextId')->willReturn(null);
		$this->mapper->expects($this->once())->method('insert')->willReturnCallback(function (ApplicationSetting $setting) {
			$this->assertSame(3, $setting->getContextId());
			$this->assertSame('manager', $setting->getLastEditBy());
			return $setting;
		});

		$result = $this->service->setSchema(3, self::SCHEMA, 'manager');

		$this->assertSame(['contact', 'defaultView', 'maxOpen'], array_keys(get_object_vars($result['schema']->properties)));
	}

	public static function invalidValues(): array {
		return [
			'undeclared name' => [['contact' => 'a', 'colour' => 'red']],
			'wrong type' => [['contact' => 12]],
			'outside the enum' => [['contact' => 'a', 'defaultView' => 'view_9']],
			'required missing' => [['contact' => null, 'defaultView' => 'view_1']],
			'above the maximum' => [['contact' => 'a', 'maxOpen' => 500]],
			'below the minimum' => [['contact' => 'a', 'maxOpen' => 0]],
		];
	}

	public function testSavingOneValueKeepsTheOthersAndNullRemovesOne(): void {
		$this->allow(true, true);
		$this->mapper->method('findByContextId')->willReturn($this->stored(self::SCHEMA, ['contact' => 'a@b.nl', 'defaultView' => 'view_1', 'maxOpen' => 5]));
		$this->mapper->expects($this->once())->method('update')->willReturnArgument(0);

		$result = $this->service->setValues(3, ['maxOpen' => 50, 'defaultView' => null], 'manager');

		$this->assertEquals((object)['contact' => 'a@b.nl', 'maxOpen' => 50], $result['values']);
	}

	#[DataProvider('invalidValues')]
	public function testValuesThatDoNotMatchTheSchemaAreRefused(array $values): void {
		$this->allow(true, true);
		$this->mapper->method('findByContextId')->willReturn($this->stored(self::SCHEMA));
		$this->mapper->expects($this->never())->method('update');

		$this->expectException(BadRequestError::class);
		$this->service->setValues(3, $values, 'manager');
	}

	public function testASchemaWithAnUnknownTypeIsRefused(): void {
		$this->allow(true, true);

		$this->expectException(BadRequestError::class);
		$this->service->setSchema(3, ['type' => 'object', 'properties' => ['x' => ['type' => 'colour']]], 'manager');
	}

	public function testDeletingTheApplicationRemovesItsSettings(): void {
		$this->mapper->expects($this->once())->method('deleteByContextId')->with(3)->willReturn(1);

		$this->service->deleteForContext(3);
	}

	public function testExportCarriesTheSchemaAndTheValues(): void {
		$this->mapper->method('findByContextId')->with(3)->willReturn($this->stored(self::SCHEMA, ['contact' => 'a@b.nl']));

		$this->assertSame(['schema' => self::SCHEMA, 'values' => ['contact' => 'a@b.nl']], $this->service->export(3));
	}

	public function testExportOfAnApplicationWithoutSettingsIsEmpty(): void {
		$this->mapper->method('findByContextId')->willReturn(null);

		$this->assertSame(['schema' => [], 'values' => []], $this->service->export(3));
	}

	public function testASchemaWithARequiredEntryThatIsNotANameIsABadRequest(): void {
		$this->allow(true, true);
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestError::class);
		$this->service->setSchema(3, ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'required' => [['a']]], 'manager');
	}

	public function testAWriteLocksTheApplicationFirstAndFindsNothingWhenItIsGone(): void {
		$this->allow(true, true);
		$this->applicationExists = false;
		$this->mapper->expects($this->never())->method('findByContextId');
		$this->mapper->expects($this->never())->method('insert');
		$this->mapper->expects($this->never())->method('update');

		foreach ([
			fn () => $this->service->setValues(3, ['contact' => 'a@b.nl'], 'manager'),
			fn () => $this->service->setSchema(3, self::SCHEMA, 'manager'),
			fn () => $this->service->import(3, ['schema' => self::SCHEMA, 'values' => ['contact' => 'a@b.nl']], 'manager'),
		] as $write) {
			try {
				$write();
				$this->fail('A write to a deleted application is refused.');
			} catch (NotFoundError) {
				$this->addToAssertionCount(1);
			}
		}
		$this->assertSame([3, 3, 3], $this->locked);
	}

	public static function invalidImports(): array {
		return [
			'not an object' => ['nope'],
			'schema not an object' => [['schema' => 'x', 'values' => []]],
			'value not declared' => [['schema' => self::SCHEMA, 'values' => ['contact' => 'a@b.nl', 'other' => 1]]],
			'required value missing' => [['schema' => self::SCHEMA, 'values' => []]],
			'value outside the enum' => [['schema' => self::SCHEMA, 'values' => ['contact' => 'a@b.nl', 'defaultView' => 'view_9']]],
			'values without a schema' => [['values' => ['contact' => 'a@b.nl']]],
			'a required entry that is not a name' => [['schema' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'required' => [['a']]], 'values' => ['a' => 'x']]],
			'required that is not a list' => [['schema' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'required' => 'a'], 'values' => ['a' => 'x']]],
		];
	}

	#[DataProvider('invalidImports')]
	public function testAnImportWhoseValuesDoNotMatchItsSchemaIsRefusedBeforeWriting(mixed $settings): void {
		$this->allow(true, true);
		$this->mapper->expects($this->never())->method('insert');
		$this->mapper->expects($this->never())->method('update');
		$this->mapper->expects($this->never())->method('deleteByContextId');

		$this->expectException(BadRequestError::class);
		$this->service->import(3, $settings, 'manager');
	}

	public function testAManagerImportsSchemaAndValuesTogether(): void {
		$this->allow(true, true);
		$this->mapper->method('findByContextId')->willReturn(null);
		$this->mapper->expects($this->once())->method('insert')->willReturnCallback(function (ApplicationSetting $setting) {
			$this->assertSame(3, $setting->getContextId());
			$this->assertSame(self::SCHEMA, $setting->getSchemaArray());
			$this->assertSame(['contact' => 'a@b.nl'], $setting->getValuesArray());
			$this->assertSame('manager', $setting->getLastEditBy());
			return $setting;
		});

		$this->service->import(3, ['schema' => self::SCHEMA, 'values' => ['contact' => 'a@b.nl']], 'manager');
	}

	public function testImportingEmptySettingsRemovesTheStoredOnes(): void {
		$this->allow(true, true);
		$this->mapper->expects($this->once())->method('deleteByContextId')->with(3);
		$this->mapper->expects($this->never())->method('insert');

		$this->service->import(3, ['schema' => [], 'values' => []], 'manager');
	}

	public function testAReaderCannotImportSettings(): void {
		$this->allow(true, false);
		$this->mapper->expects($this->never())->method('insert');
		$this->mapper->expects($this->never())->method('update');

		$this->expectException(PermissionError::class);
		$this->service->import(3, ['schema' => self::SCHEMA, 'values' => ['contact' => 'a@b.nl']], 'reader');
	}

	public function testSomeoneWhoCannotSeeTheApplicationGets404OnImport(): void {
		$this->allow(false, false);
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(NotFoundError::class);
		$this->service->import(3, ['schema' => self::SCHEMA, 'values' => ['contact' => 'a@b.nl']], 'stranger');
	}

	public function testRestoreStoresTheSettingsOfANewApplicationWithoutAPermissionLookup(): void {
		$this->permissions->expects($this->never())->method('canManageContextById');
		$this->mapper->method('findByContextId')->willReturn(null);
		$this->mapper->expects($this->once())->method('insert')->willReturnArgument(0);

		$this->service->restore(11, ['schema' => self::SCHEMA, 'values' => ['contact' => 'a@b.nl']], 'owner');
	}
}
