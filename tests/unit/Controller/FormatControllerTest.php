<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\FormatController;
use OCA\Tables\Db\Format;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\FormatInUseError;
use OCA\Tables\Formats\FormatLabelTranslator;
use OCA\Tables\Service\FormatService;
use OCA\Tables\Service\FormatValueValidator;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

class FormatControllerTest extends TestCase {
	/**
	 * Nextcloud lets only administrators call controller methods without NoAdminRequired.
	 *
	 * @dataProvider methodAccess
	 */
	public function testOnlyReadingIsOpenToEveryone(string $method, bool $isOpenToEveryone): void {
		$attributes = (new ReflectionMethod(FormatController::class, $method))->getAttributes(NoAdminRequired::class);

		$this->assertSame($isOpenToEveryone, $attributes !== []);
	}

	/**
	 * @return array<string, array{string, bool}>
	 */
	public static function methodAccess(): array {
		return [
			'index' => ['index', true],
			'show' => ['show', true],
			'create' => ['create', false],
			'update' => ['update', false],
			'previewUpdate' => ['previewUpdate', false],
			'destroy' => ['destroy', false],
		];
	}

	public function testOnlyAdministratorsListDisabledFormats(): void {
		$formatService = $this->createMock(FormatService::class);
		$formatService->expects($this->exactly(2))->method('findAll')
			->willReturnCallback(fn (bool $includeDisabled): array => $includeDisabled ? [$this->format(), $this->format()] : [$this->format()]);

		$this->assertCount(1, $this->createController($formatService, false)->index()->getData());
		$this->assertCount(2, $this->createController($formatService, true)->index()->getData());
	}

	public function testAnInvalidDefinitionIsABadRequest(): void {
		$formatService = $this->createMock(FormatService::class);
		$formatService->method('create')->willThrowException(new BadRequestError('A format named email already exists.'));

		$response = $this->createController($formatService, true)->create('email', 'Email', 'text', ['match' => [['var' => 'value'], '@']]);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['message' => 'A format named email already exists.'], $response->getData());
	}

	public function testDeletingAFormatInUseAnswersWithTheNumberOfBrokenColumns(): void {
		$formatService = $this->createMock(FormatService::class);
		$formatService->method('delete')->willThrowException(new FormatInUseError(3));

		$response = $this->createController($formatService, true)->destroy(5);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame(3, $response->getData()['brokenColumnsCount']);
	}

	public function testDeletingPassesOnTheConfirmedNumberOfBrokenColumns(): void {
		$formatService = $this->createMock(FormatService::class);
		$formatService->expects($this->once())->method('delete')->with(5, 3)->willReturn($this->format());

		$response = $this->createController($formatService, true)->destroy(5, 3);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testPreviewAnswersWithTheEffectOfTheChange(): void {
		$changedFormat = $this->format();
		$formatService = $this->createMock(FormatService::class);
		$formatService->expects($this->once())->method('previewUpdate')->with(5, null, ['match' => [['var' => 'value'], '^a']], null, null)->willReturn($changedFormat);
		$formatValueValidator = $this->createMock(FormatValueValidator::class);
		$formatValueValidator->method('previewFormatChange')->with($changedFormat)->willReturn(['columnsCount' => 2, 'failingValuesCount' => 7, 'failingValuesCapped' => false]);

		$response = $this->createController($formatService, true, $formatValueValidator)->previewUpdate(5, null, ['match' => [['var' => 'value'], '^a']]);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['columnsCount' => 2, 'failingValuesCount' => 7, 'failingValuesCapped' => false], $response->getData());
	}

	public function testPreviewOfARefusedChangeIsABadRequest(): void {
		$formatService = $this->createMock(FormatService::class);
		$formatService->method('previewUpdate')->willThrowException(new BadRequestError('Formats shipped with Tables cannot be changed, but they can be enabled or disabled.'));

		$response = $this->createController($formatService, true)->previewUpdate(1, 'Mail');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	private function format(): Format {
		$format = new Format();
		$format->setRule('{"match":[{"var":"value"},"@"]}');
		return $format;
	}

	private function createController(FormatService $formatService, bool $isAdmin, ?FormatValueValidator $formatValueValidator = null): FormatController {
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('isAdmin')->willReturn($isAdmin);
		return new FormatController(
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(IL10N::class),
			'alice',
			$formatService,
			$formatValueValidator ?? $this->createMock(FormatValueValidator::class),
			$groupManager,
			$this->createMock(FormatLabelTranslator::class),
		);
	}
}
