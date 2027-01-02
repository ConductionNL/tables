<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\AOCSController;
use OCA\Tables\Controller\Api1Controller;
use OCA\Tables\Controller\RowLockedResponse;
use OCA\Tables\Db\RowLock;
use OCA\Tables\Errors\RowLockedError;
use OCP\AppFramework\Http;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RowLockedResponseTest extends TestCase {
	public function testApi1AndApi2AnswerALockedRowThroughTheSameHelper(): void {
		$helperFile = (new \ReflectionClass(RowLockedResponse::class))->getFileName();
		foreach ([Api1Controller::class, AOCSController::class] as $controller) {
			self::assertContains(RowLockedResponse::class, class_uses($controller), $controller . ' uses the shared locked row response');
			$own = array_filter(
				(new \ReflectionClass($controller))->getMethods(),
				static fn (\ReflectionMethod $method) => $method->getFileName() !== $helperFile
					&& in_array($method->getName(), ['rowLockedResponse', 'handleRowLockedError'], true),
			);
			self::assertSame([], array_values($own), $controller . ' keeps no copy of its own');
		}
	}

	public function testTheResponseNamesTheLockHolderAndLogsTheLock(): void {
		$lock = new RowLock();
		$lock->setRowId(7);
		$lock->setUserId('robert');
		$lock->setExpiresAt(new \DateTime('2027-01-02T10:00:00+00:00'));
		$error = new RowLockedError($lock);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('info')
			->with('A locked row was encountered: The row is locked by robert.', ['exception' => $error]);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []) => vsprintf($text, $parameters));

		$subject = new class($logger) {
			use RowLockedResponse {
				rowLockedResponse as public;
			}

			public function __construct(
				protected LoggerInterface $logger,
			) {
			}
		};
		$response = $subject->rowLockedResponse($error, $l10n);

		self::assertSame(Http::STATUS_LOCKED, $response->getStatus());
		self::assertSame([
			'message' => 'The row is locked by robert.',
			'lock' => ['rowId' => 7, 'userId' => 'robert', 'expiresAt' => '2027-01-02T10:00:00+00:00'],
		], $response->getData());
	}
}
