<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\PublicRowOCSController;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\RowLock;
use OCA\Tables\Db\Share;
use OCA\Tables\Errors\RowLockedError;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\ShareService;
use OCP\AppFramework\Http;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;

/**
 * The row routes of a table link: a row written through the link is stored without the
 * link's token as its author, and a locked row does not tell the visitor who holds the lock.
 */
class PublicRowOCSControllerLinkTest extends TestCase {
	private const TOKEN = 'abcdefgh12345678';

	private RowService&MockObject $rowService;
	private Row2Mapper&MockObject $row2Mapper;
	private PublicRowOCSController $controller;

	protected function setUp(): void {
		$share = new Share();
		$share->setId(41);
		$share->setNodeType('table');
		$share->setNodeId(3);
		$share->setPermissionRead(true);
		$share->setPermissionCreate(true);
		$share->setPermissionUpdate(true);
		$share->setPermissionDelete(true);

		$shareService = $this->createMock(ShareService::class);
		$shareService->method('findByToken')->willReturn($share);
		$this->rowService = $this->createMock(RowService::class);
		$this->rowService->method('formatRowsForPublicShare')->willReturn([['id' => 7, 'tableId' => 3, 'data' => []]]);
		$this->row2Mapper = $this->createMock(Row2Mapper::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		$reflection = new ReflectionClass(PublicRowOCSController::class);
		$this->controller = $reflection->newInstanceWithoutConstructor();
		$properties = [
			'shareService' => $shareService,
			'rowService' => $this->rowService,
			'row2Mapper' => $this->row2Mapper,
			'logger' => $this->createMock(LoggerInterface::class),
			'n' => $l10n,
		];
		foreach ($properties as $name => $value) {
			$reflection->getProperty($name)->setValue($this->controller, $value);
		}
	}

	private function assertAuthorWithoutToken(): void {
		$this->row2Mapper->expects($this->once())->method('setUserId')->with($this->callback(
			static fn (string $author): bool => $author === Share::ROW_AUTHOR_LINK && !str_contains($author, self::TOKEN),
		));
	}

	public function testACreatedRowIsNotStoredWithTheTokenAsItsAuthor(): void {
		$this->assertAuthorWithoutToken();
		$this->rowService->method('create')->willReturn(new Row2());

		$this->assertSame(Http::STATUS_OK, $this->controller->createRow(self::TOKEN, ['5' => 'Ann'])->getStatus());
	}

	public function testAnUpdatedRowIsNotStoredWithTheTokenAsItsEditor(): void {
		$this->assertAuthorWithoutToken();
		$this->rowService->method('updateSet')->willReturn(new Row2());

		$this->assertSame(Http::STATUS_OK, $this->controller->updateRow(self::TOKEN, 7, ['5' => 'Ann'])->getStatus());
	}

	public function testADeletedRowIsNotStoredWithTheTokenAsItsEditor(): void {
		$this->assertAuthorWithoutToken();
		$this->rowService->method('delete')->willReturn(new Row2());

		$this->assertSame(Http::STATUS_OK, $this->controller->deleteRow(self::TOKEN, 7)->getStatus());
	}

	/**
	 * @return RowLockedError a lock on row 7 held by jdoe
	 */
	private static function lockedByJdoe(): RowLockedError {
		$lock = new RowLock();
		$lock->setRowId(7);
		$lock->setTableId(3);
		$lock->setUserId('jdoe');
		$lock->setExpiresAt(new \DateTime('2027-01-02 12:00:00'));
		return new RowLockedError($lock);
	}

	public function testALockedRowDoesNotNameTheLockHolderOnUpdate(): void {
		$this->rowService->method('updateSet')->willThrowException(self::lockedByJdoe());

		$response = $this->controller->updateRow(self::TOKEN, 7, ['5' => 'Ann']);

		$this->assertSame(Http::STATUS_LOCKED, $response->getStatus());
		$this->assertStringNotContainsString('jdoe', json_encode($response->getData(), JSON_THROW_ON_ERROR));
		$this->assertSame(7, $response->getData()['lock']['rowId']);
		$this->assertArrayHasKey('expiresAt', $response->getData()['lock']);
	}

	public function testALockedRowDoesNotNameTheLockHolderOnDelete(): void {
		$this->rowService->method('delete')->willThrowException(self::lockedByJdoe());

		$response = $this->controller->deleteRow(self::TOKEN, 7);

		$this->assertSame(Http::STATUS_LOCKED, $response->getStatus());
		$this->assertStringNotContainsString('jdoe', json_encode($response->getData(), JSON_THROW_ON_ERROR));
	}
}
