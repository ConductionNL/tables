<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\ApplicationSettingsController;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Service\ApplicationSettingsService;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ApplicationSettingsControllerTest extends TestCase {
	private const SETTINGS = ['contextId' => 7, 'schema' => ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]], 'values' => ['city' => 'Utrecht']];

	private ApplicationSettingsController $controller;
	private ApplicationSettingsService&MockObject $service;

	protected function setUp(): void {
		parent::setUp();
		$this->service = $this->createMock(ApplicationSettingsService::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->controller = new ApplicationSettingsController(
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$l10n,
			'alice',
			$this->service,
		);
	}

	public function testEachRouteAsksTheServiceForTheSignedInUser(): void {
		$this->service->expects($this->once())->method('get')->with(7, 'alice')->willReturn(self::SETTINGS);
		$this->service->expects($this->once())->method('setSchema')->with(7, self::SETTINGS['schema'], 'alice')->willReturn(self::SETTINGS);
		$this->service->expects($this->once())->method('setValues')->with(7, ['city' => 'Utrecht'], 'alice')->willReturn(self::SETTINGS);

		foreach ([
			$this->controller->show(7),
			$this->controller->updateSchema(7, self::SETTINGS['schema']),
			$this->controller->updateValues(7, ['city' => 'Utrecht']),
		] as $response) {
			$this->assertSame([Http::STATUS_OK, self::SETTINGS], [$response->getStatus(), $response->getData()]);
		}
	}

	public static function errors(): array {
		return [
			'a reader writes' => [new PermissionError('Only managers change the settings.'), Http::STATUS_FORBIDDEN],
			'unknown application' => [new NotFoundError('Application not found'), Http::STATUS_NOT_FOUND],
			'a value the schema refuses' => [new BadRequestError('city must be a string.'), Http::STATUS_BAD_REQUEST],
			'database failure' => [new InternalError('gone'), Http::STATUS_INTERNAL_SERVER_ERROR],
		];
	}

	#[DataProvider('errors')]
	public function testAWriteErrorIsAnsweredWithItsStatus(\Exception $error, int $status): void {
		$this->service->method('setSchema')->willThrowException($error);
		$this->service->method('setValues')->willThrowException($error);

		foreach ([$this->controller->updateSchema(7, []), $this->controller->updateValues(7, [])] as $response) {
			$this->assertSame($status, $response->getStatus());
			$this->assertArrayHasKey('message', $response->getData());
		}
	}

	public function testAnApplicationTheUserCannotSeeIsNotFound(): void {
		$this->service->method('get')->willThrowException(new NotFoundError('Application not found'));

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->show(7)->getStatus());
	}

	public function testTheApiDocumentsThatSavedValuesMergeIntoTheStoredOnes(): void {
		foreach (['openapi.json', 'openapi-full.json'] as $file) {
			$spec = json_decode((string)file_get_contents(__DIR__ . '/../../../' . $file), true, 512, JSON_THROW_ON_ERROR);
			$operation = $spec['paths']['/ocs/v2.php/apps/tables/api/2/applications/{contextId}/settings/values']['put'];

			$this->assertStringContainsString('a setting left out keeps its value and null removes it', $operation['description'], $file);
			$this->assertStringNotContainsString('replace the stored', $operation['description'], $file);
		}
	}

	public function testTheSettingsAndPreferencesTypesCarryTheApplicationName(): void {
		foreach (['openapi.json', 'openapi-full.json'] as $file) {
			$schemas = json_decode((string)file_get_contents(__DIR__ . '/../../../' . $file), true, 512, JSON_THROW_ON_ERROR)['components']['schemas'];

			$this->assertArrayHasKey('ApplicationSettings', $schemas, $file);
			$this->assertArrayHasKey('ApplicationPreferences', $schemas, $file);
			$this->assertArrayNotHasKey('ContextSettings', $schemas, $file);
			$this->assertArrayNotHasKey('ContextPreferences', $schemas, $file);
		}
	}
}
