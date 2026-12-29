<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OC\AppFramework\DependencyInjection\DIContainer;
use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\Row2;
use OCA\Tables\Model\ViewUpdateInput;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCA\Tables\Service\Support\DefaultAuditLogService;
use OCA\Tables\Service\TableSchemaService;
use OCA\Tables\Service\TableService;
use OCA\Tables\Service\ViewService;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Importing a schema whose enum has no x-tables-options into a table that already has the column,
 * against the database: stored values and view filters keep the label they had.
 */
class TableSchemaEnumOptionsTest extends TestCase {
	private const USER = 'admin';

	private DIContainer $container;
	private TableSchemaService $schemaService;
	private RowService $rowService;
	private ?int $tableId = null;

	protected function setUp(): void {
		if (!Server::get(IUserManager::class)->userExists(self::USER)) {
			$this->markTestSkipped('The instance has no user ' . self::USER . '.');
		}
		// services built for this user, as in a request of theirs, apart from the shared app container
		$this->container = new DIContainer(Application::APP_ID);
		$this->container->registerParameter('userId', self::USER);
		$this->container->registerService(AuditLogServiceInterface::class, static fn (ContainerInterface $c) => $c->get(DefaultAuditLogService::class));
		$this->schemaService = $this->container->get(TableSchemaService::class);
		$this->rowService = $this->container->get(RowService::class);
	}

	protected function tearDown(): void {
		if ($this->tableId !== null) {
			$this->container->get(TableService::class)->delete($this->tableId, self::USER);
		}
	}

	public function testAReorderedAndExtendedEnumKeepsTheLabelsOfStoredValuesAndFilters(): void {
		[$column, $viewId] = $this->givenTableWithStatus(['open', 'closed'], ['open', 'closed', 'closed']);

		$preview = $this->schemaService->previewChanges($this->tableId, $this->schemaWithStatusEnum(['new', 'closed', 'open']), self::USER);
		$this->schemaService->importIntoTable($this->tableId, $this->schemaWithStatusEnum(['new', 'closed', 'open']), [], [], self::USER);

		$this->assertSame(
			[['id' => 3, 'label' => 'new'], ['id' => 2, 'label' => 'closed'], ['id' => 1, 'label' => 'open']],
			$preview['columns']['modify'][0]['changes']['selectionOptions']['to'],
		);
		$imported = $this->container->get(ColumnService::class)->find($column->getId(), self::USER);
		$this->assertSame([3 => 'new', 2 => 'closed', 1 => 'open'], array_column($imported->getSelectionOptionsArray() ?? [], 'label', 'id'));
		$this->assertSame(['open', 'closed', 'closed'], $this->labelsOfRows($imported, $this->rowService->findAllByTable($this->tableId, self::USER)));
		$this->assertSame(['closed', 'closed'], $this->labelsOfRows($imported, $this->rowService->findAllByView($viewId, self::USER)));
	}

	public function testARemovedLabelsIdIsNotGivenToANewLabel(): void {
		[$column] = $this->givenTableWithStatus(['open', 'closed'], ['open', 'closed']);

		$this->schemaService->importIntoTable($this->tableId, $this->schemaWithStatusEnum(['closed', 'archived']), [], [], self::USER);

		$imported = $this->container->get(ColumnService::class)->find($column->getId(), self::USER);
		$this->assertSame([2 => 'closed', 3 => 'archived'], array_column($imported->getSelectionOptionsArray() ?? [], 'label', 'id'));
		$this->assertSame([null, 'closed'], $this->labelsOfRows($imported, $this->rowService->findAllByTable($this->tableId, self::USER)));
	}

	public function testDefaultsFollowTheirLabel(): void {
		$schema = $this->schemaWithStatusEnum(['open', 'closed']);
		$schema['properties']['tags'] = ['type' => 'array', 'title' => 'Tags', 'items' => ['type' => 'string', 'enum' => ['red', 'blue']], 'uniqueItems' => true];
		$import = $this->schemaService->importAsNewTable($schema, [], self::USER);
		$this->tableId = (int)$import['table']['id'];

		$schema = $this->schemaWithStatusEnum(['new', 'open', 'closed']);
		$schema['properties']['status']['default'] = 'open';
		$schema['properties']['tags'] = ['type' => 'array', 'title' => 'Tags', 'items' => ['type' => 'string', 'enum' => ['green', 'blue', 'red']], 'uniqueItems' => true, 'default' => ['red', 'green']];
		$this->schemaService->importIntoTable($this->tableId, $schema, [], [], self::USER);

		$columns = [];
		foreach ($this->container->get(ColumnService::class)->findAllByTable($this->tableId, self::USER) as $column) {
			$columns[(string)$column->getTechnicalName()] = $column;
		}
		$this->assertSame('1', $columns['status']->getSelectionDefault());
		$this->assertSame([3 => 'green', 2 => 'blue', 1 => 'red'], array_column($columns['tags']->getSelectionOptionsArray() ?? [], 'label', 'id'));
		$this->assertSame([1, 3], json_decode((string)$columns['tags']->getSelectionDefault(), true));
	}

	/**
	 * A table imported from a schema with the status enum, with rows that have the statuses and a
	 * view that filters on closed.
	 *
	 * @param list<string> $labels
	 * @param list<string> $rowStatuses
	 * @return array{Column, int} the status column and the view's id
	 */
	private function givenTableWithStatus(array $labels, array $rowStatuses): array {
		$import = $this->schemaService->importAsNewTable($this->schemaWithStatusEnum($labels), [], self::USER);
		$this->tableId = (int)$import['table']['id'];
		$column = $this->container->get(ColumnService::class)->findAllByTable($this->tableId, self::USER)[0];
		$this->assertSame([1 => 'open', 2 => 'closed'], array_column($column->getSelectionOptionsArray() ?? [], 'label', 'id'), 'a new table numbers the options by position');
		foreach ($rowStatuses as $status) {
			$id = array_column($column->getSelectionOptionsArray() ?? [], 'id', 'label')[$status];
			$this->rowService->create($this->tableId, null, [['columnId' => $column->getId(), 'value' => $id]], self::USER);
		}
		$viewService = $this->container->get(ViewService::class);
		$view = $viewService->create('Closed', null, $this->container->get(TableService::class)->find($this->tableId, false, self::USER), self::USER);
		$viewService->update($view->getId(), ViewUpdateInput::fromInputArray([
			'columns' => [$column->getId()],
			'filter' => [[['columnId' => $column->getId(), 'operator' => 'is-equal', 'value' => '@selection-id-2']]],
		]), self::USER);
		return [$column, $view->getId()];
	}

	/**
	 * @param list<string> $labels
	 * @return array<string, mixed>
	 */
	private function schemaWithStatusEnum(array $labels): array {
		return [
			'$schema' => 'https://json-schema.org/draft/2020-12/schema',
			'title' => 'Tickets',
			'type' => 'object',
			'properties' => ['status' => ['type' => 'string', 'title' => 'Status', 'enum' => $labels]],
		];
	}

	/**
	 * @param list<Row2> $rows
	 * @return list<?string>
	 */
	private function labelsOfRows(Column $column, array $rows): array {
		$labels = array_column($column->getSelectionOptionsArray() ?? [], 'label', 'id');
		$values = [];
		foreach ($rows as $row) {
			$value = array_column($row->getData(), 'value', 'columnId')[$column->getId()] ?? null;
			$values[] = $value === null ? null : $labels[(int)$value] ?? null;
		}
		return $values;
	}
}
