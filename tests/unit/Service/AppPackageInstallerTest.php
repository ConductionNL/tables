<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Service\AppPackageInstaller;
use OCA\Tables\Service\ManifestImportService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IAppConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

class AppPackageInstallerTest extends TestCase {
	private const APP = 'tables_app_crm';
	private const MANIFEST = ['format' => 'nextcloud-tables-application', 'formatVersion' => 1];

	private ManifestImportService&MockObject $importService;
	private IGroupManager&MockObject $groupManager;
	private IUserSession&MockObject $userSession;
	/** @var array<string, int|string> */
	private array $config = [];
	private AppPackageInstaller $installer;
	private ?string $activeUser = null;

	protected function setUp(): void {
		$this->importService = $this->createMock(ManifestImportService::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturnCallback(fn (string $app, string $key): int => (int)($this->config[$app . '/' . $key] ?? 0));
		$appConfig->method('getValueString')->willReturnCallback(fn (string $app, string $key): string => (string)($this->config[$app . '/' . $key] ?? ''));
		$appConfig->method('setValueInt')->willReturnCallback(function (string $app, string $key, int $value): bool {
			$this->config[$app . '/' . $key] = $value;
			return true;
		});
		$appConfig->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value): bool {
			$this->config[$app . '/' . $key] = $value;
			return true;
		});
		$appConfig->method('deleteKey')->willReturnCallback(function (string $app, string $key): void {
			unset($this->config[$app . '/' . $key]);
		});
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->willReturnCallback(fn (string $uid): IUser => $this->user($uid));
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(ManifestImportService::class)->willReturnCallback(function (): ManifestImportService {
			$this->assertNotNull($this->activeUser, 'The import service is resolved only once the owner is the active user.');
			return $this->importService;
		});
		$this->userSession->method('setVolatileActiveUser')->willReturnCallback(function (?IUser $user): void {
			$this->activeUser = $user?->getUID();
		});
		$this->installer = new AppPackageInstaller($container, $appConfig, $this->groupManager, $this->userSession, $userManager);
	}

	public function testInstallingFromTheCommandLineGivesTheApplicationToTheFirstAdmin(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->adminGroup(['zoe', 'admin']);
		$this->importService->expects($this->once())->method('importNew')->with(self::MANIFEST, 'admin')->willReturn(['context' => 42]);
		$this->importService->expects($this->never())->method('import');

		$this->assertSame(42, $this->installer->installOrUpdate(self::APP, self::MANIFEST));
		$this->assertSame([self::APP . '/context_id' => 42, self::APP . '/owner' => 'admin'], $this->config);
	}

	public function testTheSignedInAdminWhoInstallsOwnsTheApplication(): void {
		$this->userSession->method('getUser')->willReturn($this->user('carol'));
		$this->groupManager->method('isAdmin')->with('carol')->willReturn(true);
		$this->importService->expects($this->once())->method('importNew')->with(self::MANIFEST, 'carol')->willReturn(['context' => 7]);

		$this->installer->installOrUpdate(self::APP, self::MANIFEST);

		$this->assertSame('carol', $this->config[self::APP . '/owner']);
	}

	public function testAnUpdateImportsOverTheSameApplicationAsItsOwner(): void {
		$this->config = [self::APP . '/context_id' => 42, self::APP . '/owner' => 'admin'];
		$this->importService->expects($this->once())->method('import')->with(42, self::MANIFEST, 'admin', false);
		$this->importService->expects($this->never())->method('importNew');

		$this->assertSame(42, $this->installer->installOrUpdate(self::APP, self::MANIFEST));
	}

	public function testAnUpdateWhoseApplicationWasDeletedCreatesItAgain(): void {
		$this->config = [self::APP . '/context_id' => 42, self::APP . '/owner' => 'admin'];
		$this->userSession->method('getUser')->willReturn(null);
		$this->adminGroup(['admin']);
		$this->importService->method('import')->willThrowException(new DoesNotExistException('gone'));
		$this->importService->expects($this->once())->method('importNew')->willReturn(['context' => 43]);

		$this->assertSame(43, $this->installer->installOrUpdate(self::APP, self::MANIFEST));
		$this->assertSame(43, $this->config[self::APP . '/context_id']);
	}

	public function testAnUpdateThePreviewRefusesChangesNothing(): void {
		$this->config = [self::APP . '/context_id' => 42, self::APP . '/owner' => 'admin'];
		$this->importService->method('import')->willThrowException(new BadRequestError('column type differs'));
		$this->importService->expects($this->never())->method('importNew');

		try {
			$this->installer->installOrUpdate(self::APP, self::MANIFEST);
			$this->fail('A refused update must not pass.');
		} catch (BadRequestError) {
		}
		$this->assertSame([self::APP . '/context_id' => 42, self::APP . '/owner' => 'admin'], $this->config);
	}

	public function testWithoutAnAdministratorNothingIsImported(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->adminGroup([]);
		$this->importService->expects($this->never())->method('importNew');

		$this->expectException(InternalError::class);
		$this->installer->installOrUpdate(self::APP, self::MANIFEST);
	}

	/**
	 * @param list<string> $uids
	 */
	private function adminGroup(array $uids): void {
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn(array_map(fn (string $uid): IUser => $this->user($uid), $uids));
		$this->groupManager->method('get')->with('admin')->willReturn($group);
	}

	private function user(string $uid): IUser&MockObject {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;
	}
}
