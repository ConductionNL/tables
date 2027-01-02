<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit;

use OCA\Tables\Db\Application;
use OCA\Tables\Db\ApplicationMapper;
use OCA\Tables\Db\ApplicationNodeRelationMapper;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\RowCellDatetimeMapper;
use OCA\Tables\Db\RowCellNumberMapper;
use OCA\Tables\Db\RowCellSelectionMapper;
use OCA\Tables\Db\RowCellTag;
use OCA\Tables\Db\RowCellTagMapper;
use OCA\Tables\Db\RowCellText;
use OCA\Tables\Db\RowCellTextMapper;
use OCA\Tables\Db\RowCellUsergroupMapper;
use OCA\Tables\Db\RowSleeveMapper;
use OCA\Tables\Db\Share;
use OCA\Tables\Db\ShareMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Service\ApplicationService;
use OCA\Tables\Service\ApplicationSettingsService;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\FavoritesService;
use OCA\Tables\Service\MenuService;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\ShareService;
use OCA\Tables\Service\TableService;
use OCA\Tables\Service\TagService;
use OCA\Tables\Service\ViewService;
use OCA\Tables\UserMigration\TablesMigrator;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUser;
use OCP\UserMigration\IExportDestination;
use OCP\UserMigration\IImportSource;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;

class TablesMigratorTest extends TestCase {
	private TablesMigrator $migrator;
	private $l10n;
	private $tableMapper;
	private $columnMapper;
	private $rowSleeveMapper;
	private $viewMapper;
	private $contextMapper;
	private $shareMapper;
	private $contextNodeRelationMapper;
	private $favoritesService;
	private $tableService;
	private $rowCellNumberMapper;
	private $rowCellSelectionMapper;
	private $rowCellTextMapper;
	private $rowCellUsergroupMapper;
	private RowCellTagMapper&MockObject $rowCellTagMapper;
	private TagService&MockObject $tagService;
	private $rowCellDatetimeMapper;
	private $viewService;
	private $columnService;
	private $rowService;
	private $contextService;
	private $shareService;
	private $menuService;
	private ApplicationSettingsService&MockObject $contextSettingsService;

	protected function setUp(): void {
		$this->l10n = $this->createMock(IL10N::class);
		$this->tableMapper = $this->createMock(TableMapper::class);
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->rowSleeveMapper = $this->createMock(RowSleeveMapper::class);
		$this->viewMapper = $this->createMock(ViewMapper::class);
		$this->contextMapper = $this->createMock(ApplicationMapper::class);
		$this->shareMapper = $this->createMock(ShareMapper::class);
		$this->contextNodeRelationMapper = $this->createMock(ApplicationNodeRelationMapper::class);
		$this->favoritesService = $this->createMock(FavoritesService::class);
		$this->tableService = $this->createMock(TableService::class);
		$this->rowCellNumberMapper = $this->createMock(RowCellNumberMapper::class);
		$this->rowCellSelectionMapper = $this->createMock(RowCellSelectionMapper::class);
		$this->rowCellTextMapper = $this->createMock(RowCellTextMapper::class);
		$this->rowCellUsergroupMapper = $this->createMock(RowCellUsergroupMapper::class);
		$this->rowCellTagMapper = $this->createMock(RowCellTagMapper::class);
		$this->tagService = $this->createMock(TagService::class);
		$this->rowCellDatetimeMapper = $this->createMock(RowCellDatetimeMapper::class);
		$this->viewService = $this->createMock(ViewService::class);
		$this->columnService = $this->createMock(ColumnService::class);
		$this->rowService = $this->createMock(RowService::class);
		$this->contextService = $this->createMock(ApplicationService::class);
		$this->shareService = $this->createMock(ShareService::class);

		$this->menuService = $this->createMock(MenuService::class);
		$this->contextSettingsService = $this->createMock(ApplicationSettingsService::class);
		$this->migrator = new TablesMigrator(
			$this->l10n,
			$this->tableMapper,
			$this->columnMapper,
			$this->rowSleeveMapper,
			$this->viewMapper,
			$this->contextMapper,
			$this->shareMapper,
			$this->contextNodeRelationMapper,
			$this->favoritesService,
			$this->tableService,
			$this->rowCellNumberMapper,
			$this->rowCellSelectionMapper,
			$this->rowCellTextMapper,
			$this->rowCellUsergroupMapper,
			$this->rowCellTagMapper,
			$this->tagService,
			$this->rowCellDatetimeMapper,
			$this->viewService,
			$this->columnService,
			$this->rowService,
			$this->contextService,
			$this->shareService,
			$this->menuService,
			$this->createMock(IJobList::class),
			$this->contextSettingsService,
		);
	}

	public function testGetId(): void {
		$this->assertSame('tables', $this->migrator->getId());
	}

	public function testGetDisplayName(): void {
		$this->l10n->method('t')->willReturn('Tables');
		$this->assertSame('Tables', $this->migrator->getDisplayName());
	}

	public function testGetDescription(): void {
		$this->l10n->method('t')->willReturn('desc');
		$this->assertSame('desc', $this->migrator->getDescription());
	}

	public function testGetEstimatedExportSize(): void {
		$user = $this->createMock(IUser::class);
		$this->assertSame(0, $this->migrator->getEstimatedExportSize($user));
	}

	public function testExportSuccess(): void {
		$user = $this->createMock(IUser::class);
		$exportDestination = $this->createMock(IExportDestination::class);
		$output = $this->createMock(NullOutput::class);

		$user->method('getUID')->willReturn('user1');
		$this->favoritesService->method('findAll')->willReturn([]);
		$this->tableMapper->method('findAll')->willReturn([]);
		$this->columnMapper->method('findAllByTableIds')->willReturn([]);
		$this->rowSleeveMapper->method('findAllByTableIds')->willReturn([]);
		$this->viewMapper->method('findAll')->willReturn([]);
		$this->contextMapper->method('findAll')->willReturn([]);
		$this->shareMapper->method('findAllSharesForTablesAndContexts')->willReturn([]);
		$this->rowCellNumberMapper->method('findAllByRowIdsAndColumnIds')->willReturn([]);
		$this->rowCellSelectionMapper->method('findAllByRowIdsAndColumnIds')->willReturn([]);
		$this->rowCellTextMapper->method('findAllByRowIdsAndColumnIds')->willReturn([]);
		$this->rowCellDatetimeMapper->method('findAllByRowIdsAndColumnIds')->willReturn([]);
		$this->rowCellUsergroupMapper->method('findAllByRowIdsAndColumnIds')->willReturn([]);

		$exportDestination->expects($this->atLeastOnce())->method('addFileContents');
		$this->migrator->export($user, $exportDestination, $output);
		$this->assertTrue(true);
	}

	public function testExportWritesTheWidgetsAndTheMenuOfEveryContext(): void {
		$user = $this->createMock(IUser::class);
		$exportDestination = $this->createMock(IExportDestination::class);
		$user->method('getUID')->willReturn('user1');
		$this->favoritesService->method('findAll')->willReturn([]);
		$this->tableMapper->method('findAll')->willReturn([]);
		$this->columnMapper->method('findAllByTableIds')->willReturn([]);
		$this->rowSleeveMapper->method('findAllByTableIds')->willReturn([]);
		$this->viewMapper->method('findAll')->willReturn([]);
		$this->shareMapper->method('findAllSharesForTablesAndContexts')->willReturn([]);

		$context = new Application();
		$context->id = 3;
		$context->setPages([5 => ['id' => 5, 'page_type' => 'grid', 'content' => []]]);
		$this->contextService->method('findAll')->willReturn([$context]);
		$widget = ['id' => 9, 'type' => 'text', 'settings' => ['text' => 'Hi'], 'source' => null];
		$this->contextService->expects($this->once())->method('addWidgetsToPages')->with([$context])
			->willReturnCallback(static function (array $contexts) use ($widget): void {
				$contexts[0]->setPages([5 => ['id' => 5, 'page_type' => 'grid', 'content' => [], 'widgets' => [$widget]]]);
			});

		$menu = [['parent' => null, 'title' => 'Site', 'displayTitle' => 'Site', 'icon' => null, 'description' => null, 'target' => ['url' => 'https://nextcloud.com']]];
		$this->menuService->method('export')->with($context, 'user1')->willReturn($menu);
		$settings = ['schema' => ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]], 'values' => ['city' => 'Utrecht']];
		$this->contextSettingsService->method('exportObjects')->with(3)->willReturn($settings);

		$files = [];
		$exportDestination->method('addFileContents')->willReturnCallback(static function (string $path, string $content) use (&$files): void {
			$files[$path] = $content;
		});
		$this->migrator->export($user, $exportDestination, $this->createMock(NullOutput::class));

		$contexts = json_decode($files['contexts.json'], true);
		$this->assertSame([$widget], $contexts[0]['pages'][5]['widgets']);
		$this->assertSame($menu, $contexts[0]['menu']);
		$this->assertSame($settings, $contexts[0]['settings']);
	}

	public function testExportLeavesOutThePagesTheGroupsOfTheUserHide(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('reader');
		foreach ([$this->favoritesService, $this->tableMapper, $this->viewMapper] as $mock) {
			$mock->method('findAll')->willReturn([]);
		}
		$this->columnMapper->method('findAllByTableIds')->willReturn([]);
		$this->rowSleeveMapper->method('findAllByTableIds')->willReturn([]);
		$this->shareMapper->method('findAllSharesForTablesAndContexts')->willReturn([]);

		$everyPage = new Application();
		$everyPage->id = 3;
		$everyPage->setPages([5 => ['id' => 5], 6 => ['id' => 6]]);
		$this->contextMapper->method('findAll')->willReturn([$everyPage]);
		$visiblePages = new Application();
		$visiblePages->id = 3;
		$visiblePages->setPages([5 => ['id' => 5]]);
		$this->contextService->method('findAll')->with('reader')->willReturn([$visiblePages]);

		$files = [];
		$exportDestination = $this->createMock(IExportDestination::class);
		$exportDestination->method('addFileContents')->willReturnCallback(static function (string $path, string $content) use (&$files): void {
			$files[$path] = $content;
		});
		$this->migrator->export($user, $exportDestination, new NullOutput());

		$contexts = json_decode($files['contexts.json'], true);
		$this->assertSame([5], array_keys($contexts[0]['pages']), 'a page limited to groups the user is in none of stays out of the export');
	}

	public function testExportCarriesTagCellsWithTheNameOfTheirTag(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user1');
		foreach ([$this->favoritesService, $this->tableMapper, $this->viewMapper, $this->contextMapper] as $mock) {
			$mock->method('findAll')->willReturn([]);
		}
		$this->columnMapper->method('findAllByTableIds')->willReturn([]);
		$this->rowSleeveMapper->method('findAllByTableIds')->willReturn([]);
		$this->shareMapper->method('findAllSharesForTablesAndContexts')->willReturn([]);
		$this->rowCellTagMapper->method('findAllByRowIdsAndColumnIds')->willReturn([$this->tagCell(7), $this->tagCell(8)]);
		$this->tagService->method('namesForIds')->with([7, 8], 'user1')->willReturn([7 => 'Urgent']);

		$files = [];
		$exportDestination = $this->createMock(IExportDestination::class);
		$exportDestination->method('addFileContents')->willReturnCallback(static function (string $path, string $content) use (&$files): void {
			$files[$path] = $content;
		});
		$this->migrator->export($user, $exportDestination, new NullOutput());

		$tagCells = json_decode($files['row_cell_tag.json'], true);
		$this->assertCount(1, $tagCells, 'a cell of a tag that no longer exists, or that the user cannot see, is left out');
		$this->assertSame(['Urgent', 7], [$tagCells[0]['tagName'], $tagCells[0]['value']]);
	}

	public function testImportMapsTagCellsToTheTagsOfTheSameName(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user1');
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('pathExists')->willReturnCallback(static fn (string $path): bool => $path === 'row_cell_tag.json');
		$importSource->method('getFileContents')->willReturnCallback(static fn (string $file): string => match ($file) {
			'tables.json' => json_encode([['id' => 1, 'title' => 'Test']]),
			'columns.json' => json_encode([['id' => 10, 'tableId' => 1]]),
			'rows.json' => json_encode([['id' => 5, 'tableId' => 1]]),
			'row_cell_tag.json' => json_encode([
				['rowId' => 5, 'columnId' => 10, 'value' => 7, 'tagName' => 'Urgent', 'lastEditAt' => '2026-11-03 10:00:00'],
				['rowId' => 5, 'columnId' => 10, 'value' => 8, 'tagName' => 'Secret', 'lastEditAt' => '2026-11-03 10:00:00'],
			]),
			default => json_encode([]),
		});
		$this->tableService->method('importTable')->willReturn(new Table());
		$this->columnService->method('importColumn')->willReturn(20);
		$this->rowService->method('importRow')->willReturn(50);
		$this->tableMapper->method('getDBConnection')->willReturn(new class {
			public function beginTransaction(): void {
			}
			public function commit(): void {
			}
			public function rollBack(): void {
			}
		});
		$this->tagService->method('idsByName')->with(['Urgent', 'Secret'], 'user1', true)->willReturn(['urgent' => 42]);

		$inserted = [];
		$this->rowCellTagMapper->method('insert')->willReturnCallback(static function (RowCellTag $cell) use (&$inserted): RowCellTag {
			$inserted[] = [$cell->getRowId(), $cell->getColumnId(), $cell->getValue()];
			return $cell;
		});
		$this->migrator->import($user, $importSource, new NullOutput());

		$this->assertSame([[50, 20, 42]], $inserted, 'the tag the user can neither assign nor create is left out');
	}

	private function tagCell(int $tagId): RowCellTag {
		$cell = new RowCellTag();
		$cell->setRowId(1);
		$cell->setColumnId(10);
		$cell->setValue($tagId);
		return $cell;
	}

	public function testExportFailure(): void {
		$user = $this->createMock(IUser::class);
		$exportDestination = $this->createMock(IExportDestination::class);
		$output = $this->createMock(NullOutput::class);

		$user->method('getUID')->willReturn('user1');
		$this->favoritesService->method('findAll')->willThrowException(new \Exception('fail'));

		$this->expectException(\Exception::class);
		$this->migrator->export($user, $exportDestination, $output);
	}

	public function testImportSuccess(): void {
		$user = $this->createMock(IUser::class);
		$importSource = $this->createMock(IImportSource::class);
		$output = $this->createMock(NullOutput::class);

		$user->method('getUID')->willReturn('user1');

		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getFileContents')->willReturn(json_encode([]));

		$this->tableMapper->method('getDBConnection')->willReturn(new class {
			public function beginTransaction() {
			}
			public function commit() {
			}
			public function rollBack() {
			}
		});

		$this->tableService->method('importTable')->willReturn($this->createMock(Table::class));
		$this->favoritesService->method('findAll')->willReturn([]);
		$this->columnService->method('importColumn')->willReturn(1);
		$this->rowService->method('importRow')->willReturn(1);
		$this->viewService->method('importView');
		$this->shareService->method('importShare');
		$this->contextService->method('importContext')->willReturn($this->createMock(Application::class));

		$output->expects($this->atLeastOnce())->method('writeln');
		$this->migrator->import($user, $importSource, $output);
		$this->assertTrue(true);
	}

	public function testImportFailure(): void {
		$user = $this->createMock(IUser::class);
		$importSource = $this->createMock(IImportSource::class);
		$output = $this->createMock(NullOutput::class);

		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getFileContents')->willThrowException(new \Exception('fail'));

		$this->tableMapper->method('getDBConnection')->willReturn(new class {
			public function beginTransaction() {
			}
			public function commit() {
			}
			public function rollBack() {
			}
		});

		$this->expectException(\Exception::class);
		$this->migrator->import($user, $importSource, $output);
	}

	public function testImportWithInvalidJson(): void {
		$user = $this->createMock(IUser::class);
		$importSource = $this->createMock(IImportSource::class);
		$output = $this->createMock(NullOutput::class);

		$user->method('getUID')->willReturn('user1');
		$importSource->method('getMigratorVersion')->willReturn(1);

		$importSource->method('getFileContents')->willReturn('{invalid json');

		$this->tableMapper->method('getDBConnection')->willReturn(new class {
			public function beginTransaction() {
			}
			public function commit() {
			}
			public function rollBack() {
			}
		});

		$output->expects($this->atLeastOnce())->method('writeln');
		$this->expectException(\Exception::class);
		$this->migrator->import($user, $importSource, $output);
	}

	public function testImportAppliesColumnOrderAndSortWithColumnIdRemapping(): void {
		$user = $this->createMock(IUser::class);
		$importSource = $this->createMock(IImportSource::class);
		$output = new NullOutput();

		$user->method('getUID')->willReturn('user1');
		$importSource->method('getMigratorVersion')->willReturn(1);

		$tableData = [
			'id' => 1,
			'title' => 'Test',
			'columnOrder' => [['columnId' => 10, 'order' => 1, 'readonly' => false, 'mandatory' => false]],
			'sort' => [['columnId' => 10, 'mode' => 'ASC']],
		];

		$importSource->method('getFileContents')->willReturnCallback(static fn (string $file): string => match ($file) {
			'tables.json' => json_encode([$tableData]),
			'columns.json' => json_encode([['id' => 10, 'tableId' => 1]]),
			default => json_encode([]),
		});

		$newTable = new Table();
		$this->tableService->method('importTable')->willReturn($newTable);
		$this->columnService->method('importColumn')->willReturn(20);
		$this->rowService->method('importRow')->willReturn(1);

		$this->tableMapper->method('getDBConnection')->willReturn(new class {
			public function beginTransaction(): void {
			}
			public function commit(): void {
			}
			public function rollBack(): void {
			}
		});
		$this->tableMapper->method('update')->willReturnArgument(0);

		$this->migrator->import($user, $importSource, $output);

		$this->assertSame(
			json_encode([['columnId' => 20, 'order' => 1, 'readonly' => false, 'mandatory' => false]]),
			$newTable->getColumnOrder()
		);
		$this->assertSame(
			json_encode([['columnId' => 20, 'mode' => 'ASC']]),
			$newTable->getSort()
		);
	}

	public function testImportRemapsViewCardSources(): void {
		$user = $this->createMock(IUser::class);
		$importSource = $this->createMock(IImportSource::class);
		$output = new NullOutput();

		$user->method('getUID')->willReturn('user1');
		$importSource->method('getMigratorVersion')->willReturn(1);

		$tableData = [
			'id' => 1,
			'title' => 'Test',
		];
		$columns = [
			['id' => 10, 'tableId' => 1],
			['id' => 11, 'tableId' => 1],
		];
		$views = [
			[
				'id' => 30,
				'tableId' => 1,
				'title' => 'Nested settings',
				'columnSettings' => [['columnId' => 10, 'order' => 0]],
				'viewSettings' => [
					'cardBackgroundSource' => 10,
					'cardTitleSource' => 11,
				],
			],
			[
				'id' => 31,
				'tableId' => 1,
				'title' => 'Without settings',
				'columnSettings' => [['columnId' => 11, 'order' => 0]],
			],
		];

		$importSource->method('getFileContents')->willReturnCallback(static fn (string $file): string => match ($file) {
			'tables.json' => json_encode([$tableData]),
			'columns.json' => json_encode($columns),
			'views.json' => json_encode($views),
			default => json_encode([]),
		});

		$newTable = new Table();
		$newTable->setId(100);
		$this->tableService->method('importTable')->willReturn($newTable);
		$this->columnService->method('importColumn')->willReturnOnConsecutiveCalls(20, 21);
		$this->rowService->method('importRow')->willReturn(1);

		$this->tableMapper->method('getDBConnection')->willReturn(new class {
			public function beginTransaction(): void {
			}
			public function commit(): void {
			}
			public function rollBack(): void {
			}
		});

		$importedViews = [];
		$this->viewService->expects($this->exactly(2))
			->method('importView')
			->with(
				$this->identicalTo(100),
				$this->callback(static function (array $view) use (&$importedViews): bool {
					$importedViews[] = $view;
					return true;
				}),
				$this->identicalTo('user1'),
			);

		$this->migrator->import($user, $importSource, $output);

		$this->assertSame(
			[
				'cardBackgroundSource' => 20,
				'cardTitleSource' => 21,
			],
			$importedViews[0]['viewSettings']
		);
		$this->assertSame(20, $importedViews[0]['columnSettings'][0]['columnId']);
		$this->assertArrayNotHasKey('viewSettings', $importedViews[1]);
		$this->assertSame(21, $importedViews[1]['columnSettings'][0]['columnId']);
	}

	public function testImportImportsEachApplicationOnceWithItsTablesAndViews(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user1');
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getOriginalUid')->willReturn('user1');
		$context = ['id' => 7, 'name' => 'Projects', 'owner' => 'user1', 'ownerType' => 0, 'nodes' => [
			['id' => 1, 'node_id' => 1, 'node_type' => 0],
			['id' => 2, 'node_id' => 2, 'node_type' => 0],
			['id' => 3, 'node_id' => 30, 'node_type' => 1],
		]];
		$importSource->method('getFileContents')->willReturnCallback(static fn (string $file): string => match ($file) {
			'tables.json' => json_encode([['id' => 1, 'uuid' => 'tasks-uuid', 'title' => 'Tasks'], ['id' => 2, 'uuid' => 'people-uuid', 'title' => 'People']]),
			'views.json' => json_encode([['id' => 30, 'uuid' => 'team-uuid', 'tableId' => 2, 'title' => 'Team'], ['id' => 31, 'uuid' => 'team-uuid', 'tableId' => 2, 'title' => 'Team again']]),
			'contexts.json' => json_encode([$context]),
			default => json_encode([]),
		});
		$this->tableMapper->method('getDBConnection')->willReturn($this->createMock(IDBConnection::class));
		$this->tableService->method('importTable')->willReturnCallback(static function (array $table): Table {
			$newTable = new Table();
			$newTable->setId($table['id'] * 100);
			return $newTable;
		});
		$this->viewService->method('importView')->willReturnCallback(static function (int $tableId, array $view): View {
			$newView = new View();
			$newView->setId($view['id'] * 10);
			return $newView;
		});

		$this->contextService->expects($this->once())
			->method('importContext')
			->with($context, 'user1', [1 => 100, 2 => 200], [30 => 300, 31 => 310], ['table' => ['tasks-uuid' => [100], 'people-uuid' => [200]], 'view' => ['team-uuid' => [300, 310]]])
			->willReturn($this->createMock(Application::class));

		$this->migrator->import($user, $importSource, new NullOutput());
	}

	public function testTheRightsOfAnApplicationShareTravelFromExportToImport(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user1');
		$this->favoritesService->method('findAll')->willReturn([]);
		$this->tableMapper->method('findAll')->willReturn([]);
		$this->columnMapper->method('findAllByTableIds')->willReturn([]);
		$this->rowSleeveMapper->method('findAllByTableIds')->willReturn([]);
		$this->viewMapper->method('findAll')->willReturn([]);
		$context = new Application();
		$context->id = 7;
		$this->contextService->method('findAll')->willReturn([$context]);
		$share = new Share();
		$share->setNodeType('context');
		$share->setNodeId(7);
		$share->setReceiver('reader');
		$share->setReceiverType('user');
		$share->setPermissionRead(true);
		$share->setPermissionCreate(false);
		$share->setPermissionUpdate(true);
		$share->setPermissionDelete(false);
		$share->setPermissionManage(false);
		$this->shareMapper->method('findAllSharesForTablesAndContexts')->willReturn([$share]);
		$files = [];
		$exportDestination = $this->createMock(IExportDestination::class);
		$exportDestination->method('addFileContents')->willReturnCallback(static function (string $path, string $content) use (&$files): void {
			$files[$path] = $content;
		});

		$this->migrator->export($user, $exportDestination, $this->createMock(NullOutput::class));

		$exported = json_decode($files['shares.json'], true);
		$this->assertSame(
			['permissionRead' => true, 'permissionCreate' => false, 'permissionUpdate' => true, 'permissionDelete' => false, 'permissionManage' => false],
			array_intersect_key($exported[0], array_flip(['permissionRead', 'permissionCreate', 'permissionUpdate', 'permissionDelete', 'permissionManage'])),
		);

		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn($this->migrator->getVersion());
		$importSource->method('getOriginalUid')->willReturn('user1');
		$importSource->method('getFileContents')->willReturnCallback(static fn (string $file): string => match ($file) {
			'contexts.json' => json_encode([['id' => 7, 'name' => 'Projects', 'owner' => 'user1', 'ownerType' => 0, 'nodes' => []]]),
			'shares.json' => $files['shares.json'],
			default => json_encode([]),
		});
		$this->tableMapper->method('getDBConnection')->willReturn($this->createMock(IDBConnection::class));
		$imported = new Application();
		$imported->id = 70;
		$this->contextService->method('importContext')->willReturn($imported);
		$this->shareService->expects($this->once())->method('importShare')->with(70, $exported[0], 'user1');

		$this->migrator->import($user, $importSource, new NullOutput());
	}

	public function testTheMigratorVersionSaysExportsCarryTheRightsOfApplicationShares(): void {
		$this->assertSame(2, $this->migrator->getVersion());
	}

	/**
	 * @return array<string, array{int, array<string, bool>, array<string, bool>}>
	 */
	public static function importedShareProvider(): array {
		$none = ['permissionRead' => false, 'permissionCreate' => false, 'permissionUpdate' => false, 'permissionDelete' => false, 'permissionManage' => false];
		$data = ['permissionRead' => true, 'permissionCreate' => true, 'permissionUpdate' => true, 'permissionDelete' => true, 'permissionManage' => false];
		$readOnly = ['permissionRead' => true] + $none;
		$unset = ['permissionManage' => false];
		return [
			'an application share from an export before share rights gets the four data rights' => [1, $none, $data],
			'an application share without data flags from an export before share rights gets the four data rights' => [1, $unset, $data],
			'a narrowed application share from a version 1 export keeps its flags, as an upgrade in place does' => [1, $readOnly, $readOnly],
			'a narrowed application share with manage from a version 1 export keeps its data flags without manage' => [1, ['permissionManage' => true] + $readOnly, $readOnly],
			'an application share from an export with share rights keeps its flags' => [2, $none, $none],
		];
	}

	/**
	 * @param array<string, bool> $expected
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('importedShareProvider')]
	public function testAnImportedApplicationShareGetsTheRightsItHadOnTheExportingInstance(int $version, array $flags, array $expected): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user1');
		$exported = ['nodeType' => 'context', 'nodeId' => 7, 'receiver' => 'reader', 'receiverType' => 'user', 'displayMode' => 1] + $flags;
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn($version);
		$importSource->method('getOriginalUid')->willReturn('user1');
		$importSource->method('getFileContents')->willReturnCallback(static fn (string $file): string => match ($file) {
			'contexts.json' => json_encode([['id' => 7, 'name' => 'Projects', 'owner' => 'user1', 'ownerType' => 0, 'nodes' => []]]),
			'shares.json' => json_encode([$exported]),
			default => json_encode([]),
		});
		$this->tableMapper->method('getDBConnection')->willReturn($this->createMock(IDBConnection::class));
		$imported = new Application();
		$imported->id = 70;
		$this->contextService->method('importContext')->willReturn($imported);
		$this->shareService->expects($this->once())->method('importShare')->with(70, array_merge($exported, $expected), 'user1');

		$this->migrator->import($user, $importSource, new NullOutput());
	}

	public function testImportTakesTheApplicationsTheExportingUserOwnedAndSkipsSharedOnes(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('new-uid');
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getOriginalUid')->willReturn('old-uid');
		$own = ['id' => 7, 'name' => 'Notes', 'owner' => 'old-uid', 'ownerType' => 0, 'nodes' => [], 'menu' => [['title' => 'Site', 'target' => ['url' => 'https://nextcloud.com']]]];
		$shared = ['id' => 8, 'name' => 'Team', 'owner' => 'someone-else', 'ownerType' => 0, 'nodes' => []];
		$groupOwned = ['id' => 9, 'name' => 'Group', 'owner' => 'old-uid', 'ownerType' => 1, 'nodes' => []];
		$importSource->method('getFileContents')->willReturnCallback(static fn (string $file): string => match ($file) {
			'contexts.json' => json_encode([$own, $shared, $groupOwned]),
			default => json_encode([]),
		});
		$this->tableMapper->method('getDBConnection')->willReturn($this->createMock(IDBConnection::class));
		$newContext = new Application();
		$newContext->setId(70);
		$this->contextService->expects($this->once())
			->method('importContext')
			->with($own, 'new-uid', [], [], ['table' => [], 'view' => []])
			->willReturn($newContext);
		$output = $this->createMock(OutputInterface::class);
		$skipped = [];
		$output->method('writeln')->willReturnCallback(static function (string $line) use (&$skipped): void {
			if (str_starts_with($line, 'Skipping application')) {
				$skipped[] = $line;
			}
		});
		$this->shareService->expects($this->never())->method('importShare');

		$this->migrator->import($user, $importSource, $output);

		$this->assertSame(['Skipping application 8: the exported user did not own it.', 'Skipping application 9: the exported user did not own it.'], $skipped);
	}

	public function testImportPointsTheFilterAndSortOfAViewAtTheImportedColumns(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user1');
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$view = [
			'id' => 30,
			'tableId' => 1,
			'title' => 'Open',
			'columnSettings' => [],
			'filter' => [
				[['columnId' => 10, 'operator' => 'is-equal', 'value' => 'open'], ['columnId' => -1, 'operator' => 'is-equal', 'value' => 3]],
				[['columnId' => 11, 'operator' => 'contains', 'value' => 'x'], ['columnId' => 99, 'operator' => 'is-empty', 'value' => '']],
			],
			'sort' => [['columnId' => 11, 'mode' => 'DESC'], ['columnId' => -2, 'mode' => 'ASC']],
		];
		$importSource->method('getFileContents')->willReturnCallback(static fn (string $file): string => match ($file) {
			'tables.json' => json_encode([['id' => 1, 'title' => 'Tasks']]),
			'columns.json' => json_encode([['id' => 10, 'tableId' => 1], ['id' => 11, 'tableId' => 1]]),
			'views.json' => json_encode([$view]),
			default => json_encode([]),
		});
		$this->tableMapper->method('getDBConnection')->willReturn($this->createMock(IDBConnection::class));
		$newTable = new Table();
		$newTable->setId(100);
		$this->tableService->method('importTable')->willReturn($newTable);
		$this->columnService->method('importColumn')->willReturnOnConsecutiveCalls(20, 21);
		$imported = null;
		$this->viewService->expects($this->once())->method('importView')
			->willReturnCallback(static function (int $tableId, array $view) use (&$imported): View {
				$imported = $view;
				$newView = new View();
				$newView->setId(300);
				return $newView;
			});

		$this->migrator->import($user, $importSource, new NullOutput());

		$this->assertSame([[20, -1], [21, 99]], array_map(static fn (array $group): array => array_column($group, 'columnId'), $imported['filter']));
		$this->assertSame([['columnId' => 21, 'mode' => 'DESC'], ['columnId' => -2, 'mode' => 'ASC']], $imported['sort']);
		$this->assertSame(['is-equal', 'open'], [$imported['filter'][0][0]['operator'], $imported['filter'][0][0]['value']]);
	}

	public function testExportKeepsThePositionsOfArrayElements(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user1');
		$table = new Table();
		$table->setId(1);
		$this->tableMapper->method('findAll')->willReturn([$table]);
		$this->favoritesService->method('findAll')->willReturn([]);
		$this->columnMapper->method('findAllByTableIds')->willReturn([]);
		$this->rowSleeveMapper->method('findAllByTableIds')->willReturn([]);
		$this->viewMapper->method('findAll')->willReturn([]);
		$this->contextMapper->method('findAll')->willReturn([]);
		$this->shareMapper->method('findAllSharesForTablesAndContexts')->willReturn([]);
		$this->rowCellTextMapper->method('findAllByRowIdsAndColumnIds')->willReturn([
			$this->textCell('b', 0),
			$this->textCell('a', 1),
			$this->textCell('b', 2),
			$this->textCell('plain', null),
		]);

		$files = [];
		$exportDestination = $this->createMock(IExportDestination::class);
		$exportDestination->method('addFileContents')->willReturnCallback(static function (string $path, string $content) use (&$files): void {
			$files[$path] = $content;
		});
		$this->migrator->export($user, $exportDestination, new NullOutput());

		$cells = json_decode($files['row_cell_text.json'], true);
		$this->assertSame([['b', 0], ['a', 1], ['b', 2], ['plain', null]], array_map(static fn (array $cell): array => [$cell['value'], $cell['position']], $cells));
	}

	public function testImportKeepsTheOrderAndDuplicatesOfArrayElements(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user1');
		$importSource = $this->createMock(IImportSource::class);
		$importSource->method('getMigratorVersion')->willReturn(1);
		$importSource->method('getFileContents')->willReturnCallback(static fn (string $file): string => match ($file) {
			'tables.json' => json_encode([['id' => 1, 'title' => 'Lists']]),
			'columns.json' => json_encode([['id' => 10, 'tableId' => 1, 'type' => 'array', 'subtype' => 'text-line']]),
			'rows.json' => json_encode([['id' => 5, 'tableId' => 1]]),
			'row_cell_text.json' => json_encode([
				['rowId' => 5, 'columnId' => 10, 'value' => 'b', 'position' => 2, 'lastEditAt' => '2026-11-25 10:00:00'],
				['rowId' => 5, 'columnId' => 10, 'value' => 'b', 'position' => 0, 'lastEditAt' => '2026-11-25 10:00:00'],
				['rowId' => 5, 'columnId' => 10, 'value' => 'a', 'position' => 1, 'lastEditAt' => '2026-11-25 10:00:00'],
			]),
			default => json_encode([]),
		});
		$newTable = new Table();
		$newTable->setId(100);
		$this->tableService->method('importTable')->willReturn($newTable);
		$this->columnService->method('importColumn')->willReturn(20);
		$this->rowService->method('importRow')->willReturn(50);
		$this->tableMapper->method('getDBConnection')->willReturn(new class {
			public function beginTransaction(): void {
			}
			public function commit(): void {
			}
			public function rollBack(): void {
			}
		});

		$inserted = [];
		$this->rowCellTextMapper->method('insert')->willReturnCallback(static function (RowCellText $cell) use (&$inserted): RowCellText {
			$inserted[] = [$cell->getRowId(), $cell->getColumnId(), $cell->getValue(), $cell->getPosition()];
			return $cell;
		});

		$this->migrator->import($user, $importSource, new NullOutput());

		$this->assertSame([[50, 20, 'b', 2], [50, 20, 'b', 0], [50, 20, 'a', 1]], $inserted);
	}

	private function textCell(string $value, ?int $position): RowCellText {
		$cell = new RowCellText();
		$cell->setRowId(5);
		$cell->setColumnId(10);
		$cell->setValue($value);
		$cell->setPosition($position);
		return $cell;
	}
}
