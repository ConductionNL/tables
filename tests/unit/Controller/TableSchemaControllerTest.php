<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Controller\TableSchemaController;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\ContextNodeRelationMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\JsonSchema\TableSchemaExporter;
use OCA\Tables\JsonSchema\TableSchemaParser;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\FormatPackService;
use OCA\Tables\Service\FormatService;
use OCA\Tables\Service\FormatValueValidator;
use OCA\Tables\Service\ContextService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RelationTargetService;
use OCA\Tables\Service\TableSchemaService;
use OCA\Tables\Service\TableService;
use OCA\Tables\Tests\Unit\JsonSchema\SchemaFixtures;
use OCA\Tables\Validation\ColumnDtoValidator;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

class TableSchemaControllerTest extends TestCase {
	private TableService&MockObject $tableService;
	private ColumnService&MockObject $columnService;
	private TableSchemaController $controller;

	protected function setUp(): void {
		$this->tableService = $this->createMock(TableService::class);
		$this->columnService = $this->createMock(ColumnService::class);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToOCSRouteAbsolute')
			->with('tables.TableSchema.export', ['id' => 7])
			->willReturn(SchemaFixtures::SCHEMA_URL);
		$formats = SchemaFixtures::formats();
		$formatService = $this->createMock(FormatService::class);
		$formatService->method('findUsableFormat')->willReturnCallback(static fn (string $technicalName): mixed => $formats[$technicalName] ?? null);

		$this->controller = new TableSchemaController(
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(IL10N::class),
			'alice',
			new TableSchemaService(
				$this->tableService,
				$this->columnService,
				$this->createMock(ColumnMapper::class),
				$formatService,
				$this->createMock(FormatPackService::class),
				new TableSchemaExporter($formatService),
				$this->createMock(TableSchemaParser::class),
				$this->createMock(IGroupManager::class),
				new ColumnDtoValidator(),
				$this->createMock(FormatValueValidator::class),
				$this->createMock(IDBConnection::class),
				$urlGenerator,
				$this->createMock(IL10N::class),
				$this->createMock(RelationTargetService::class),
				$this->createMock(PermissionsService::class),
				$this->createMock(ContextService::class),
				$this->createMock(ContextNodeRelationMapper::class),
			),
		);
	}

	public function testExportNeedsReadPermissionOnTheTable(): void {
		$method = new ReflectionMethod(TableSchemaController::class, 'export');
		$this->assertNotSame([], $method->getAttributes(NoAdminRequired::class));
		$permission = $method->getAttributes(RequirePermission::class)[0]->getArguments();

		$this->assertSame(['permission' => Application::PERMISSION_READ, 'type' => Application::NODE_TYPE_TABLE, 'idParam' => 'id'], $permission);
	}

	public function testExportsTheSchemaItselfWithItsOwnUrlAsId(): void {
		$table = SchemaFixtures::table();
		$this->tableService->expects($this->once())->method('find')->with(7, true, 'alice')->willReturn($table);
		$this->columnService->expects($this->once())->method('findAllByTable')->with(7, 'alice', $table)->willReturn(SchemaFixtures::columns());

		$response = $this->controller->export(7);

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('application/schema+json; charset=utf-8', $response->getHeaders()['Content-Type']);
		$schema = json_decode($response->render(), true, flags: JSON_THROW_ON_ERROR);
		$this->assertSame('https://json-schema.org/draft/2020-12/schema', $schema['$schema']);
		$this->assertSame(SchemaFixtures::SCHEMA_URL, $schema['$id']);
		$this->assertArrayNotHasKey('ocs', $schema);
	}

	public function testATableTheUserCannotReadIsForbidden(): void {
		$this->tableService->method('find')->willThrowException(new PermissionError('no read access'));

		$response = $this->controller->export(7);

		$this->assertInstanceOf(DataResponse::class, $response);
		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testColumnsTheUserCannotReadAreForbidden(): void {
		$this->tableService->method('find')->willReturn(SchemaFixtures::table());
		$this->columnService->method('findAllByTable')->willThrowException(new PermissionError('no read access'));

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->export(7)->getStatus());
	}

	public function testAMissingTableIsNotFound(): void {
		$this->tableService->method('find')->willThrowException(new NotFoundError('no table 7'));

		$response = $this->controller->export(7);

		$this->assertInstanceOf(DataResponse::class, $response);
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	public function testASchemaWhoseRelationMayNotConstrainItsTargetIsRefusedNamingTheColumn(): void {
		$message = 'The relation column "Owner" may only cascade or restrict when its targets are deleted if you may delete rows in its target.';
		$schemaService = $this->createMock(TableSchemaService::class);
		$schemaService->method('importAsNewTable')->willThrowException(new BadRequestError($message, 0, null, $message));
		$controller = new TableSchemaController($this->createMock(IRequest::class), $this->createMock(LoggerInterface::class), $this->createMock(IL10N::class), 'alice', $schemaService);

		$response = $controller->importAsNewTable(['type' => 'object', 'properties' => []]);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertStringContainsString('"Owner"', $response->getData()['message']);
	}
}
