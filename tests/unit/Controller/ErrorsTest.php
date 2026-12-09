<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\Errors;
use OCA\Tables\Errors\RowDeleteRefusedError;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ErrorsTest extends TestCase {
	/**
	 * @return array<string, array{string, int}>
	 */
	public static function refusalProvider(): array {
		return [
			'a restricting link' => [RowDeleteRefusedError::REASON_RESTRICTED, Http::STATUS_CONFLICT],
			'a cascade too deep' => [RowDeleteRefusedError::REASON_TOO_DEEP, Http::STATUS_CONFLICT],
			'a cascade to too many rows' => [RowDeleteRefusedError::REASON_TOO_MANY, Http::STATUS_CONFLICT],
			'a cascade without permission' => [RowDeleteRefusedError::REASON_NO_PERMISSION, Http::STATUS_FORBIDDEN],
		];
	}

	/**
	 * @dataProvider refusalProvider
	 */
	public function testARefusedRowDeleteKeepsItsMessage(string $reason, int $status): void {
		$controller = new class($this->createMock(LoggerInterface::class)) {
			use Errors;

			public function __construct(
				private LoggerInterface $logger,
			) {
			}

			public function run(\Closure $callback): DataResponse {
				return $this->handleError($callback);
			}
		};

		$response = $controller->run(static fn () => throw new RowDeleteRefusedError($reason, 'Nothing was deleted.'));

		$this->assertSame($status, $response->getStatus());
		$this->assertSame(['message' => 'Nothing was deleted.'], $response->getData());
	}
}
