<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\FormatPackController;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\FormatImportConflictError;
use OCA\Tables\Errors\FormatInUseError;
use OCA\Tables\Formats\FormatPack;
use OCA\Tables\Formats\FormatPackReader;
use OCA\Tables\Service\FormatPackService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;

class FormatPackControllerTest extends TestCase {
	private FormatPackService&MockObject $packService;
	private FormatPackController $controller;

	protected function setUp(): void {
		$this->packService = $this->createMock(FormatPackService::class);
		$reader = $this->createMock(FormatPackReader::class);
		$reader->method('readShipped')->willReturn(new FormatPack('nl', 'Netherlands', '1.0.0', []));
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('n')->willReturnCallback(static fn (string $singular, string $plural, int $count): string => str_replace('%n', (string)$count, $count === 1 ? $singular : $plural));

		$this->controller = new FormatPackController($this->createMock(IRequest::class), $this->createMock(LoggerInterface::class), $l10n, 'admin', $this->packService, $reader);
	}

	/**
	 * Nextcloud lets only administrators call controller methods without NoAdminRequired.
	 */
	public function testEveryMethodIsForAdministratorsOnly(): void {
		foreach ((new ReflectionClass(FormatPackController::class))->getMethods() as $method) {
			if ($method->getDeclaringClass()->getName() === FormatPackController::class && $method->isPublic()) {
				$this->assertSame([], $method->getAttributes(NoAdminRequired::class), $method->getName());
			}
		}
	}

	public function testAnImportWithoutAChoiceAnswersWithTheConflicts(): void {
		$conflict = [
			'technicalName' => 'nl.bsn', 'label' => 'BSN', 'status' => 'conflict', 'version' => '1.0.0',
			'installedVersion' => '1.0.0', 'installedSource' => 'custom', 'columnsCount' => 2, 'failingValuesCount' => 1,
			'failingValuesCapped' => false,
		];
		$this->packService->method('import')->willThrowException(new FormatImportConflictError([$conflict]));

		$response = $this->controller->import('nl');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame(['message' => '1 format would change; choose to keep or replace it.', 'conflicts' => [$conflict]], $response->getData());
	}

	public function testAnInvalidResolutionIsABadRequest(): void {
		$this->packService->method('import')->willThrowException(new BadRequestError('The resolution for nl.bsn has to be keep or replace.'));

		$response = $this->controller->import('nl', ['nl.bsn' => 'merge']);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['message' => 'The resolution for nl.bsn has to be keep or replace.'], $response->getData());
	}

	public function testRemovingAPackInUseAnswersWithTheBrokenColumns(): void {
		$this->packService->method('remove')->willThrowException(new FormatInUseError(3));

		$response = $this->controller->destroy('nl');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame(['message' => 'Removing this pack breaks 3 columns.', 'brokenColumnsCount' => 3], $response->getData());
	}
}
