<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Service\ApplicationPreferencesService;
use OCA\Tables\Service\PermissionsService;
use OCP\Config\IUserConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ApplicationPreferencesServiceTest extends TestCase {
	private IUserConfig&MockObject $userConfig;
	private PermissionsService&MockObject $permissions;
	private ApplicationPreferencesService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->userConfig = $this->createMock(IUserConfig::class);
		$this->permissions = $this->createMock(PermissionsService::class);
		$this->service = new ApplicationPreferencesService($this->userConfig, $this->permissions);
	}

	private function canOpen(bool $canOpen): void {
		$this->permissions->method('canAccessContextById')->willReturn($canOpen);
	}

	public function testAMemberReadsTheirOwnPreferencesUnderOneKeyPerApplication(): void {
		$this->canOpen(true);
		$this->userConfig->expects($this->once())->method('getValueArray')
			->with('bob', 'tables', 'context_preferences_3', [], true)
			->willReturn(['menuCollapsed' => true]);

		$this->assertSame(['contextId' => 3, 'preferences' => ['menuCollapsed' => true]], $this->service->get(3, 'bob'));
	}

	public function testAMemberStoresTheirOwnPreferences(): void {
		$this->canOpen(true);
		$this->userConfig->expects($this->once())->method('setValueArray')
			->with('bob', 'tables', 'context_preferences_3', ['menuCollapsed' => true], true);

		$this->assertSame(['contextId' => 3, 'preferences' => ['menuCollapsed' => true]], $this->service->set(3, ['menuCollapsed' => true], 'bob'));
	}

	public function testAnEmptyObjectRemovesThePreferences(): void {
		$this->canOpen(true);
		$this->userConfig->expects($this->never())->method('setValueArray');
		$this->userConfig->expects($this->once())->method('deleteUserConfig')->with('bob', 'tables', 'context_preferences_3');

		$this->assertSame('{"contextId":3,"preferences":{}}', json_encode($this->service->set(3, [], 'bob')));
	}

	public function testSomeoneWhoCannotOpenTheApplicationNeitherReadsNorWrites(): void {
		$this->canOpen(false);
		$this->userConfig->expects($this->never())->method('getValueArray');
		$this->userConfig->expects($this->never())->method('setValueArray');
		$this->userConfig->expects($this->never())->method('deleteUserConfig');

		foreach ([fn () => $this->service->get(3, 'eve'), fn () => $this->service->set(3, ['a' => 1], 'eve'), fn () => $this->service->set(3, [], 'eve')] as $call) {
			try {
				$call();
				$this->fail('Expected NotFoundError');
			} catch (NotFoundError $e) {
				$this->assertSame('Application not found', $e->getMessage());
			}
		}
	}

	public function testTheUserIdIsAlwaysTheCallersOwn(): void {
		$this->permissions->expects($this->exactly(2))->method('canAccessContextById')->with(3, 'bob')->willReturn(true);
		$this->userConfig->expects($this->once())->method('getValueArray')->with('bob')->willReturn([]);
		$this->userConfig->expects($this->once())->method('setValueArray')->with('bob');

		$this->service->get(3, 'bob');
		$this->service->set(3, ['theme' => 'dark'], 'bob');
	}

	public function testAListIsRefused(): void {
		$this->canOpen(true);
		$this->userConfig->expects($this->never())->method('setValueArray');

		$this->expectException(BadRequestError::class);
		$this->service->set(3, ['a', 'b'], 'bob');
	}

	public function testOversizedPreferencesAreRefused(): void {
		$this->canOpen(true);
		$this->userConfig->expects($this->never())->method('setValueArray');

		$this->expectException(BadRequestError::class);
		$this->service->set(3, ['notes' => str_repeat('x', ApplicationPreferencesService::MAX_BYTES)], 'bob');
	}

	public function testDeletingAnApplicationRemovesThePreferencesOfEveryUser(): void {
		$this->userConfig->expects($this->once())->method('deleteKey')->with('tables', 'context_preferences_9');

		$this->service->deleteForContext(9);
	}
}
