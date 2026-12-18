<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Db\ContextSetting;
use OCA\Tables\Db\ContextSettingMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class ContextSettingsServiceTest extends TestCase {
	private ContextSettingMapper&MockObject $mapper;
	private PermissionsService&MockObject $permissions;
	private ContextSettingsService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->mapper = $this->createMock(ContextSettingMapper::class);
		$this->permissions = $this->createMock(PermissionsService::class);
		$this->service = new ContextSettingsService($this->mapper, $this->permissions);
	}

	private function allow(bool $access, bool $manage): void {
		$this->permissions->method('canAccessContextById')->willReturn($access);
		$this->permissions->method('canManageContextById')->willReturn($manage);
	}

	private function stored(array $schema, array $values = []): ContextSetting {
		$setting = new ContextSetting();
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
		],
		'required' => ['contact'],
	];

	public function testAMemberReadsTheSettings(): void {
		$this->allow(true, false);
		$this->mapper->method('findByContextId')->willReturn($this->stored(self::SCHEMA, ['contact' => 'a@b.nl']));

		$result = $this->service->get(3, 'reader');

		$this->assertSame(['contact' => 'a@b.nl'], $result['values']);
		$this->assertSame('object', $result['schema']['type']);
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

		$this->assertSame('view_2', $result['values']['defaultView']);
	}

	public function testAManagerCreatesTheFirstSchema(): void {
		$this->allow(true, true);
		$this->mapper->method('findByContextId')->willReturn(null);
		$this->mapper->expects($this->once())->method('insert')->willReturnCallback(function (ContextSetting $setting) {
			$this->assertSame(3, $setting->getContextId());
			$this->assertSame('manager', $setting->getLastEditBy());
			return $setting;
		});

		$result = $this->service->setSchema(3, self::SCHEMA, 'manager');

		$this->assertSame(['contact', 'defaultView'], array_keys($result['schema']['properties']));
	}

	public static function invalidValues(): array {
		return [
			'undeclared name' => [['contact' => 'a', 'colour' => 'red']],
			'wrong type' => [['contact' => 12]],
			'outside the enum' => [['contact' => 'a', 'defaultView' => 'view_9']],
			'required missing' => [['defaultView' => 'view_1']],
		];
	}

	/**
	 * @dataProvider invalidValues
	 */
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
}
