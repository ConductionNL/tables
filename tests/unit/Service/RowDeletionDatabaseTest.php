<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Activity\ActivityManager;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\RowCellRelationMapper;
use OCA\Tables\Db\RowSleeveMapper;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Errors\RowDeleteRefusedError;
use OCA\Tables\Event\RowDeletedEvent;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Model\TableDeleteRelationMode;
use OCA\Tables\Notification\NotificationHelper;
use OCA\Tables\Service\FormatValueValidator;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowDeletionPlanner;
use OCA\Tables\Service\RowObjectInputConverter;
use OCA\Tables\Service\RowQueryResolver;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\RowVisibilityService;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * Deletes rows of projects and tasks through RowService on the real database, with the delete
 * behaviour of their relations: unlink, cascade and restrict on either side, relations with one
 * or several targets and relations to a view, cycles, the depth limit and permissions.
 */
class RowDeletionDatabaseTest extends DatabaseTestCase {
	private const USER = 'user1';

	private RowService $rowService;
	/** @var list<int> */
	private array $tableIds = [];
	/** @var list<int> */
	private array $columnIds = [];
	/** @var array<string, bool> nodes as type:id:permission */
	private array $denied = [];
	/** @var list<int> ids of the rows a RowDeletedEvent was dispatched for */
	private array $deletedEvents = [];
	/** @var list<int> ids of the rows a delete activity was triggered for */
	private array $deleteActivities = [];

	private int $projectTableId;
	private int $taskTableId;
	private int $projectName;
	private int $taskTitle;

	protected function setUp(): void {
		parent::setUp();

		$logger = $this->createMock(LoggerInterface::class);
		$userHelper = $this->createMock(UserHelper::class);
		$columnsHelper = new ColumnsHelper($userHelper, $this->createMock(CircleHelper::class));
		$rowSleeveMapper = new RowSleeveMapper($this->connectionAdapter, $logger);
		$columnMapper = new ColumnMapper($this->connectionAdapter, $logger);
		$viewMapper = new ViewMapper($this->connectionAdapter, $userHelper);
		$permissionsService = $this->createMock(PermissionsService::class);
		$permissionsService->method('canReadRowsByElementId')->willReturnCallback(
			fn (int $id, string $type): bool => !isset($this->denied[$type . ':' . $id . ':read']),
		);
		$permissionsService->method('canDeleteRowsByTableId')->willReturnCallback(
			fn (?int $id): bool => !isset($this->denied['table:' . $id . ':delete']) && !isset($this->denied['table:' . $id . ':read']),
		);
		$permissionsService->method('canDeleteRowsByViewId')->willReturnCallback(
			fn (int $id): bool => !isset($this->denied['view:' . $id . ':delete']),
		);
		$row2Mapper = new Row2Mapper(self::USER, $this->connectionAdapter, $logger, $userHelper, $rowSleeveMapper, $columnsHelper, $columnMapper, $viewMapper, $permissionsService);

		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->method('dispatchTyped')->willReturnCallback(function (Event $event): void {
			if ($event instanceof RowDeletedEvent) {
				$this->deletedEvents[] = $event->getRow()->rowId;
			}
		});
		$activityManager = $this->createMock(ActivityManager::class);
		$activityManager->method('triggerEvent')->willReturnCallback(function (string $objectType, $object, string $subject): void {
			if ($subject === ActivityManager::SUBJECT_ROW_DELETE) {
				$this->deleteActivities[] = $object->getId();
			}
		});

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		$planner = new RowDeletionPlanner(
			$columnMapper,
			$viewMapper,
			new TableMapper($this->connectionAdapter, $userHelper),
			$rowSleeveMapper,
			new RowCellRelationMapper($this->connectionAdapter),
			$row2Mapper,
			$permissionsService,
			$l10n,
			$logger,
		);

		$this->rowService = new RowService(
			$logger,
			self::USER,
			$permissionsService,
			$columnMapper,
			$viewMapper,
			$this->createMock(TableMapper::class),
			$row2Mapper,
			$eventDispatcher,
			$columnsHelper,
			$activityManager,
			$this->createMock(NotificationHelper::class),
			$this->createMock(RowVisibilityService::class),
			new RowQueryResolver(),
			$this->createMock(RowObjectInputConverter::class),
			$this->createMock(FormatValueValidator::class),
			$planner,
		);

		$this->projectTableId = $this->createTable('Projects');
		$this->projectName = $this->createColumn($this->projectTableId, 'Name', Column::TYPE_TEXT);
		$this->taskTableId = $this->createTable('Tasks');
		$this->taskTitle = $this->createColumn($this->taskTableId, 'Title', Column::TYPE_TEXT);
	}

	protected function tearDown(): void {
		foreach (['text', 'relation'] as $cellType) {
			$qb = $this->connection->getQueryBuilder();
			$qb->delete('tables_row_cells_' . $cellType)
				->where($qb->expr()->in('column_id', $qb->createNamedParameter($this->columnIds, IQueryBuilder::PARAM_INT_ARRAY)))
				->executeStatement();
		}
		foreach (['tables_row_sleeves' => 'table_id', 'tables_columns' => 'table_id', 'tables_views' => 'table_id', 'tables_tables' => 'id'] as $table => $tableIdColumn) {
			$qb = $this->connection->getQueryBuilder();
			$qb->delete($table)
				->where($qb->expr()->in($tableIdColumn, $qb->createNamedParameter($this->tableIds, IQueryBuilder::PARAM_INT_ARRAY)))
				->executeStatement();
		}
		parent::tearDown();
	}

	public function testByDefaultTheTargetsOfADeletedRowStay(): void {
		$project = $this->relation($this->taskTableId, 'Project', $this->projectTableId, []);
		$alpha = $this->createProject('Alpha');
		$task = $this->createTask('Write', [$project => $alpha]);

		$this->rowService->delete($task, null, self::USER);

		$this->assertRowsGone([$task]);
		$this->assertRowsExist([$alpha]);
	}

	public function testByDefaultTheLinksToADeletedTargetDisappearAndTheOtherTargetsKeepTheirOrder(): void {
		$project = $this->relation($this->taskTableId, 'Project', $this->projectTableId, []);
		$projects = $this->relation($this->taskTableId, 'Projects', $this->projectTableId, [Column::RELATION_MULTIPLE_ITEMS => true]);
		[$alpha, $beta, $gamma] = [$this->createProject('Alpha'), $this->createProject('Beta'), $this->createProject('Gamma')];
		$task = $this->createTask('Write', [$project => $beta, $projects => [$alpha, $beta, $gamma]]);

		$this->rowService->delete($beta, null, self::USER);

		$this->assertRowsExist([$task, $alpha, $gamma]);
		$this->assertSame([], $this->storedTargets($project, $task));
		$this->assertSame([$alpha, $gamma], $this->storedTargets($projects, $task));
	}

	/**
	 * @return array<string, array{bool}>
	 */
	public static function targetCountProvider(): array {
		return ['one target' => [false], 'several targets' => [true]];
	}

	/**
	 * @dataProvider targetCountProvider
	 */
	public function testCascadeOnDeleteDeletesTheTargets(bool $multiple): void {
		$project = $this->relation($this->taskTableId, 'Project', $this->projectTableId, [Column::RELATION_ON_DELETE => 'cascade'] + $this->multiple($multiple));
		[$alpha, $beta, $other] = [$this->createProject('Alpha'), $this->createProject('Beta'), $this->createProject('Other')];
		$task = $this->createTask('Write', [$project => $multiple ? [$alpha, $beta] : $alpha]);

		$this->rowService->delete($task, null, self::USER);

		$this->assertRowsGone($multiple ? [$task, $alpha, $beta] : [$task, $alpha]);
		$this->assertRowsExist($multiple ? [$other] : [$beta, $other]);
	}

	/**
	 * @dataProvider targetCountProvider
	 */
	public function testRestrictOnDeleteRefusesWhileTheRowHasTargets(bool $multiple): void {
		$project = $this->relation($this->taskTableId, 'Project', $this->projectTableId, [Column::RELATION_ON_DELETE => 'restrict'] + $this->multiple($multiple));
		$alpha = $this->createProject('Alpha');
		$linked = $this->createTask('Write', [$project => $multiple ? [$alpha] : $alpha]);
		$unlinked = $this->createTask('Read', []);

		$refusal = $this->refusalOf(fn () => $this->rowService->delete($linked, null, self::USER));

		$this->assertSame(RowDeleteRefusedError::REASON_RESTRICTED, $refusal->reason);
		$this->assertSame('Nothing was deleted, because rows of "Tasks" still link to other rows in column "Project", which prevents deleting them.', $refusal->getMessage());
		$this->assertRowsExist([$linked, $alpha]);

		$this->rowService->delete($unlinked, null, self::USER);
		$this->assertRowsGone([$unlinked]);
	}

	/**
	 * @dataProvider targetCountProvider
	 */
	public function testCascadeOnTargetDeleteDeletesTheRowsPointingAtIt(bool $multiple): void {
		$project = $this->relation($this->taskTableId, 'Project', $this->projectTableId, [Column::RELATION_ON_TARGET_DELETE => 'cascade'] + $this->multiple($multiple));
		[$alpha, $beta] = [$this->createProject('Alpha'), $this->createProject('Beta')];
		$forAlpha = $this->createTask('Write', [$project => $multiple ? [$beta, $alpha] : $alpha]);
		$forBeta = $this->createTask('Read', [$project => $multiple ? [$beta] : $beta]);

		$this->rowService->delete($alpha, null, self::USER);

		$this->assertRowsGone([$alpha, $forAlpha]);
		$this->assertRowsExist([$beta, $forBeta]);
	}

	/**
	 * @dataProvider targetCountProvider
	 */
	public function testRestrictOnTargetDeleteRefusesWhileRowsPointAtIt(bool $multiple): void {
		$project = $this->relation($this->taskTableId, 'Project', $this->projectTableId, [Column::RELATION_ON_TARGET_DELETE => 'restrict'] + $this->multiple($multiple));
		[$alpha, $beta] = [$this->createProject('Alpha'), $this->createProject('Beta')];
		$task = $this->createTask('Write', [$project => $multiple ? [$alpha] : $alpha]);

		$refusal = $this->refusalOf(fn () => $this->rowService->delete($alpha, null, self::USER));

		$this->assertSame(RowDeleteRefusedError::REASON_RESTRICTED, $refusal->reason);
		$this->assertSame('Nothing was deleted, because rows of "Tasks" link to the rows in column "Project", which prevents deleting them.', $refusal->getMessage());
		$this->assertRowsExist([$alpha, $task]);

		$this->rowService->delete($beta, null, self::USER);
		$this->assertRowsGone([$beta]);
	}

	public function testARestrictingLinkDoesNotHoldBackWhenBothRowsAreDeleted(): void {
		$project = $this->relation($this->taskTableId, 'Project', $this->projectTableId, [Column::RELATION_ON_DELETE => 'restrict', Column::RELATION_ON_TARGET_DELETE => 'restrict']);
		$alpha = $this->createProject('Alpha');
		$task = $this->createTask('Write', [$project => $alpha]);

		$this->rowService->deleteRows([$task, $alpha], null, self::USER);

		$this->assertRowsGone([$task, $alpha]);
	}

	public function testARestrictingLinkToARowOfATableTheUserCannotReadIsNotNamed(): void {
		$project = $this->relation($this->taskTableId, 'Project', $this->projectTableId, [Column::RELATION_ON_TARGET_DELETE => 'restrict']);
		$alpha = $this->createProject('Alpha');
		$this->createTask('Write', [$project => $alpha]);
		$this->denied['table:' . $this->taskTableId . ':read'] = true;

		$refusal = $this->refusalOf(fn () => $this->rowService->delete($alpha, null, self::USER));

		$this->assertSame('Nothing was deleted, because rows of a table you have no access to link to the rows.', $refusal->getMessage());
	}

	public function testACascadeIntoATableTheUserMayNotDeleteInDeletesNothing(): void {
		$project = $this->relation($this->taskTableId, 'Project', $this->projectTableId, [Column::RELATION_ON_DELETE => 'cascade']);
		$alpha = $this->createProject('Alpha');
		$task = $this->createTask('Write', [$project => $alpha]);
		$this->denied['table:' . $this->projectTableId . ':delete'] = true;

		$refusal = $this->refusalOf(fn () => $this->rowService->delete($task, null, self::USER));

		$this->assertSame(RowDeleteRefusedError::REASON_NO_PERMISSION, $refusal->reason);
		$this->assertSame('Nothing was deleted, because the delete would also delete rows of "Projects", where you may not delete rows.', $refusal->getMessage());
		$this->assertRowsExist([$task, $alpha]);
		$this->assertSame([], $this->deletedEvents);
	}

	public function testACascadeIntoATableTheUserCannotReadDoesNotNameIt(): void {
		$project = $this->relation($this->taskTableId, 'Project', $this->projectTableId, [Column::RELATION_ON_DELETE => 'cascade']);
		$alpha = $this->createProject('Alpha');
		$task = $this->createTask('Write', [$project => $alpha]);
		$this->denied['table:' . $this->projectTableId . ':read'] = true;

		$refusal = $this->refusalOf(fn () => $this->rowService->delete($task, null, self::USER));

		$this->assertSame('Nothing was deleted, because the delete would also delete rows of a table you have no access to.', $refusal->getMessage());
		$this->assertRowsExist([$task, $alpha]);
	}

	public function testALinkShareCannotCascade(): void {
		$project = $this->relation($this->taskTableId, 'Project', $this->projectTableId, [Column::RELATION_ON_DELETE => 'cascade']);
		$alpha = $this->createProject('Alpha');
		$task = $this->createTask('Write', [$project => $alpha]);

		$refusal = $this->refusalOf(fn () => $this->rowService->delete($task, null, ''));

		$this->assertSame(RowDeleteRefusedError::REASON_NO_PERMISSION, $refusal->reason);
		$this->assertRowsExist([$task, $alpha]);
	}

	public function testACycleWithCascadeOnBothSidesDeletesEachRowOnceAndEnds(): void {
		$project = $this->relation($this->taskTableId, 'Project', $this->projectTableId, [Column::RELATION_ON_DELETE => 'cascade', Column::RELATION_ON_TARGET_DELETE => 'cascade']);
		$mainTask = $this->relation($this->projectTableId, 'Main task', $this->taskTableId, [Column::RELATION_ON_DELETE => 'cascade', Column::RELATION_ON_TARGET_DELETE => 'cascade']);
		$alpha = $this->createProject('Alpha');
		$task = $this->createTask('Write', [$project => $alpha]);
		$this->insertLink($alpha, $mainTask, $task, null);
		$bystander = $this->createProject('Beta');

		$this->rowService->delete($alpha, null, self::USER);

		$this->assertRowsGone([$alpha, $task]);
		$this->assertRowsExist([$bystander]);
		$this->assertSame([$alpha, $task], $this->deletedEvents);
		$this->assertSame([$alpha, $task], $this->deleteActivities);
	}

	public function testACascadeOfFiveLevelsDeletesTheWholeChain(): void {
		$chain = $this->createChain(RowDeletionPlanner::MAX_CASCADE_DEPTH);

		$this->rowService->delete($chain[0], null, self::USER);

		$this->assertRowsGone($chain);
	}

	public function testACascadeDeeperThanFiveLevelsDeletesNothing(): void {
		$chain = $this->createChain(RowDeletionPlanner::MAX_CASCADE_DEPTH + 1);

		$refusal = $this->refusalOf(fn () => $this->rowService->delete($chain[0], null, self::USER));

		$this->assertSame(RowDeleteRefusedError::REASON_TOO_DEEP, $refusal->reason);
		$this->assertSame('Nothing was deleted, because the delete would cascade through relations more than 5 levels deep.', $refusal->getMessage());
		$this->assertRowsExist($chain);
	}

	public function testACascadeToAsManyRowsAsAllowedDeletesThemAll(): void {
		[$alpha, $tasks] = $this->createProjectWithCascadingTasks(RowDeletionPlanner::MAX_CASCADED_ROWS);

		$this->rowService->delete($alpha, null, self::USER);

		$this->assertRowsGone([$alpha, ...$tasks]);
	}

	public function testACascadeToMoreRowsThanAllowedDeletesNothing(): void {
		[$alpha, $tasks] = $this->createProjectWithCascadingTasks(RowDeletionPlanner::MAX_CASCADED_ROWS + 1);

		$refusal = $this->refusalOf(fn () => $this->rowService->delete($alpha, null, self::USER));

		$this->assertSame(RowDeleteRefusedError::REASON_TOO_MANY, $refusal->reason);
		$this->assertSame('Nothing was deleted, because the delete would cascade through relations to more than 1000 rows.', $refusal->getMessage());
		$this->assertRowsExist([$alpha, ...$tasks]);
		$this->assertSame([], $this->deletedEvents);
	}

	public function testATableDeleteCascadingToMoreRowsThanAllowedDeletesNothing(): void {
		[$alpha, $tasks] = $this->createProjectWithCascadingTasks(RowDeletionPlanner::MAX_CASCADED_ROWS + 1);

		$refusal = $this->refusalOf(fn () => $this->rowService->deleteAllByTable($this->projectTableId, self::USER));

		$this->assertSame(RowDeleteRefusedError::REASON_TOO_MANY, $refusal->reason);
		$this->assertRowsExist([$alpha, ...$tasks]);
	}

	public function testABulkDeleteWithOneRefusedRowDeletesNothing(): void {
		$project = $this->relation($this->taskTableId, 'Project', $this->projectTableId, [Column::RELATION_ON_DELETE => 'restrict']);
		$alpha = $this->createProject('Alpha');
		$free = $this->createTask('Read', []);
		$linked = $this->createTask('Write', [$project => $alpha]);

		$this->refusalOf(fn () => $this->rowService->deleteRows([$free, $linked], null, self::USER));

		$this->assertRowsExist([$free, $linked, $alpha]);
		$this->assertSame([], $this->deletedEvents);
	}

	public function testABulkDeleteWithARowTheUserMayNotDeleteDeletesNothing(): void {
		$free = $this->createTask('Read', []);
		$alpha = $this->createProject('Alpha');
		$this->denied['table:' . $this->projectTableId . ':delete'] = true;

		try {
			$this->rowService->deleteRows([$free, $alpha], null, self::USER);
			$this->fail('The delete was not refused.');
		} catch (PermissionError) {
		}

		$this->assertRowsExist([$free, $alpha]);
	}

	public function testABulkDeleteCascadesFromEveryRow(): void {
		$project = $this->relation($this->taskTableId, 'Project', $this->projectTableId, [Column::RELATION_ON_DELETE => 'cascade']);
		[$alpha, $beta] = [$this->createProject('Alpha'), $this->createProject('Beta')];
		$first = $this->createTask('Write', [$project => $alpha]);
		$second = $this->createTask('Read', [$project => $beta]);

		$deleted = $this->rowService->deleteRows([$first, $second], null, self::USER);

		$this->assertSame([$first, $second], array_map(static fn ($row): int => $row->getId(), $deleted));
		$this->assertRowsGone([$first, $second, $alpha, $beta]);
		$this->assertEqualsCanonicalizing([$first, $second, $alpha, $beta], $this->deletedEvents);
	}

	public function testCascadedRowsGetTheSameEventsAndActivitiesAsTheDeletedRow(): void {
		$project = $this->relation($this->taskTableId, 'Project', $this->projectTableId, [Column::RELATION_ON_TARGET_DELETE => 'cascade']);
		$alpha = $this->createProject('Alpha');
		$task = $this->createTask('Write', [$project => $alpha]);

		$this->rowService->delete($alpha, null, self::USER);

		$this->assertSame([$alpha, $task], $this->deletedEvents);
		$this->assertSame([$alpha, $task], $this->deleteActivities);
	}

	public function testARelationToAViewCascadesToTheRowsOfTheViewsTable(): void {
		$viewId = $this->createView($this->projectTableId, null);
		$project = $this->relation($this->taskTableId, 'Project', $viewId, [Column::RELATION_ON_DELETE => 'cascade'], Column::RELATION_TYPE_VIEW);
		$alpha = $this->createProject('Alpha');
		$task = $this->createTask('Write', [$project => $alpha]);

		$this->rowService->delete($task, null, self::USER);

		$this->assertRowsGone([$task, $alpha]);
	}

	public function testARelationToAViewCascadesFromADeletedRowOfTheViewsTable(): void {
		$viewId = $this->createView($this->projectTableId, null);
		$project = $this->relation($this->taskTableId, 'Project', $viewId, [Column::RELATION_ON_TARGET_DELETE => 'cascade', Column::RELATION_MULTIPLE_ITEMS => true], Column::RELATION_TYPE_VIEW);
		$alpha = $this->createProject('Alpha');
		$task = $this->createTask('Write', [$project => [$alpha]]);

		$this->rowService->delete($alpha, null, self::USER);

		$this->assertRowsGone([$alpha, $task]);
	}

	public function testARelationToAViewRestrictsDeletingARowOfTheViewsTable(): void {
		$viewId = $this->createView($this->projectTableId, null);
		$project = $this->relation($this->taskTableId, 'Project', $viewId, [Column::RELATION_ON_TARGET_DELETE => 'restrict'], Column::RELATION_TYPE_VIEW);
		$alpha = $this->createProject('Alpha');
		$task = $this->createTask('Write', [$project => $alpha]);

		$this->refusalOf(fn () => $this->rowService->delete($alpha, null, self::USER));

		$this->assertRowsExist([$alpha, $task]);
	}

	public function testACascadeThroughAViewMayDeleteRowsOfTheViewWhereTheUserMayDelete(): void {
		$viewId = $this->createView($this->projectTableId, 'Alpha');
		$project = $this->relation($this->taskTableId, 'Project', $viewId, [Column::RELATION_ON_DELETE => 'cascade', Column::RELATION_MULTIPLE_ITEMS => true], Column::RELATION_TYPE_VIEW);
		[$alpha, $beta] = [$this->createProject('Alpha'), $this->createProject('Beta')];
		$inView = $this->createTask('Write', [$project => [$alpha]]);
		$outsideView = $this->createTask('Read', [$project => [$beta]]);
		$this->denied['table:' . $this->projectTableId . ':delete'] = true;

		$this->rowService->delete($inView, null, self::USER);
		$refusal = $this->refusalOf(fn () => $this->rowService->delete($outsideView, null, self::USER));

		$this->assertRowsGone([$inView, $alpha]);
		$this->assertSame(RowDeleteRefusedError::REASON_NO_PERMISSION, $refusal->reason);
		$this->assertRowsExist([$outsideView, $beta]);
	}

	public function testATargetThatNoLongerExistsDoesNotRestrict(): void {
		$project = $this->relation($this->taskTableId, 'Project', $this->projectTableId, [Column::RELATION_ON_DELETE => 'restrict']);
		$task = $this->createTask('Write', []);
		$this->insertLink($task, $project, 999999999, null);

		$this->rowService->delete($task, null, self::USER);

		$this->assertRowsGone([$task]);
	}

	public function testDeletingATableIsRefusedWhileARestrictingRelationOfAnotherTablePointsAtIt(): void {
		$project = $this->relation($this->taskTableId, 'Project', $this->projectTableId, [Column::RELATION_ON_TARGET_DELETE => 'restrict']);
		[$alpha, $beta] = [$this->createProject('Alpha'), $this->createProject('Beta')];
		$task = $this->createTask('Write', [$project => $alpha]);

		$refusal = $this->refusalOf(fn () => $this->rowService->deleteAllByTable($this->projectTableId, self::USER));

		$this->assertSame(RowDeleteRefusedError::REASON_RESTRICTED, $refusal->reason);
		$this->assertSame('Nothing was deleted, because rows of "Tasks" link to the rows in column "Project", which prevents deleting them.', $refusal->getMessage());
		$this->assertRowsExist([$alpha, $beta, $task]);
		$this->assertSame([$alpha], $this->storedTargets($project, $task));
	}

	public function testDeletingATableCascadesToTheRowsOfAnotherTablePointingAtIt(): void {
		$project = $this->relation($this->taskTableId, 'Project', $this->projectTableId, [Column::RELATION_ON_TARGET_DELETE => 'cascade', Column::RELATION_ON_DELETE => 'cascade']);
		[$alpha, $beta] = [$this->createProject('Alpha'), $this->createProject('Beta')];
		$forAlpha = $this->createTask('Write', [$project => $alpha]);
		$forBeta = $this->createTask('Read', [$project => $beta]);
		$unlinked = $this->createTask('Rest', []);

		$this->rowService->deleteAllByTable($this->projectTableId, self::USER);

		$this->assertRowsGone([$alpha, $beta, $forAlpha, $forBeta]);
		$this->assertRowsExist([$unlinked]);
		$this->assertEqualsCanonicalizing([$forAlpha, $forBeta], $this->deletedEvents);
		$this->assertEqualsCanonicalizing([$forAlpha, $forBeta], $this->deleteActivities);
	}

	public function testDeletingATableRemovesTheLinksOfAnotherTableThatUnlinks(): void {
		$project = $this->relation($this->taskTableId, 'Project', $this->projectTableId, []);
		$projects = $this->relation($this->taskTableId, 'Projects', $this->projectTableId, [Column::RELATION_MULTIPLE_ITEMS => true]);
		[$alpha, $beta] = [$this->createProject('Alpha'), $this->createProject('Beta')];
		$task = $this->createTask('Write', [$project => $alpha, $projects => [$alpha, $beta]]);

		$this->rowService->deleteAllByTable($this->projectTableId, self::USER);

		$this->assertRowsGone([$alpha, $beta]);
		$this->assertRowsExist([$task]);
		$this->assertSame([], $this->storedTargets($project, $task));
		$this->assertSame([], $this->storedTargets($projects, $task));
		$this->assertSame([], $this->deletedEvents);
	}

	public function testDeletingATableIgnoresItsOwnRelations(): void {
		$parent = $this->relation($this->projectTableId, 'Parent', $this->projectTableId, [Column::RELATION_ON_DELETE => 'restrict', Column::RELATION_ON_TARGET_DELETE => 'restrict']);
		$mainTask = $this->relation($this->projectTableId, 'Main task', $this->taskTableId, [Column::RELATION_ON_DELETE => 'cascade']);
		$blocker = $this->relation($this->projectTableId, 'Blocker', $this->taskTableId, [Column::RELATION_ON_DELETE => 'restrict']);
		[$alpha, $beta] = [$this->createProject('Alpha'), $this->createProject('Beta')];
		$this->insertLink($beta, $parent, $alpha, null);
		[$write, $read] = [$this->createTask('Write', []), $this->createTask('Read', [])];
		$this->insertLink($alpha, $mainTask, $write, null);
		$this->insertLink($beta, $blocker, $read, null);

		$this->rowService->deleteAllByTable($this->projectTableId, self::USER);

		$this->assertRowsGone([$alpha, $beta]);
		$this->assertRowsExist([$write, $read]);
		$this->assertSame([], $this->storedTargets($parent, $beta));
		$this->assertSame([], $this->storedTargets($mainTask, $alpha));
	}

	public function testATableDeleteCascadeFollowsTheRelationsOfTheRowsItReaches(): void {
		$project = $this->relation($this->taskTableId, 'Project', $this->projectTableId, [Column::RELATION_ON_TARGET_DELETE => 'cascade']);
		$subtaskOf = $this->relation($this->taskTableId, 'Subtask of', $this->taskTableId, [Column::RELATION_ON_TARGET_DELETE => 'cascade']);
		$alpha = $this->createProject('Alpha');
		$task = $this->createTask('Write', [$project => $alpha]);
		$subtask = $this->createTask('Outline', [$subtaskOf => $task]);
		$other = $this->createTask('Read', []);

		$this->rowService->deleteAllByTable($this->projectTableId, self::USER);

		$this->assertRowsGone([$alpha, $task, $subtask]);
		$this->assertRowsExist([$other]);
	}

	public function testATableDeleteCascadingIntoATableTheUserMayNotDeleteInDeletesNothing(): void {
		$project = $this->relation($this->taskTableId, 'Project', $this->projectTableId, [Column::RELATION_ON_TARGET_DELETE => 'cascade']);
		$alpha = $this->createProject('Alpha');
		$task = $this->createTask('Write', [$project => $alpha]);
		$this->denied['table:' . $this->taskTableId . ':delete'] = true;

		$refusal = $this->refusalOf(fn () => $this->rowService->deleteAllByTable($this->projectTableId, self::USER));

		$this->assertSame(RowDeleteRefusedError::REASON_NO_PERMISSION, $refusal->reason);
		$this->assertSame('Nothing was deleted, because the delete would also delete rows of "Tasks", where you may not delete rows.', $refusal->getMessage());
		$this->assertRowsExist([$alpha, $task]);
	}

	public function testAnAdminTableDeleteCascadesWithoutPermissionChecksAndNamesTheRestrictingTable(): void {
		$project = $this->relation($this->taskTableId, 'Project', $this->projectTableId, [Column::RELATION_ON_TARGET_DELETE => 'cascade']);
		$alpha = $this->createProject('Alpha');
		$task = $this->createTask('Write', [$project => $alpha]);
		$this->denied['table:' . $this->taskTableId . ':delete'] = true;
		$this->denied['table:' . $this->taskTableId . ':read'] = true;

		$this->rowService->deleteAllByTable($this->projectTableId, '', TableDeleteRelationMode::FollowAsAdmin);

		$this->assertRowsGone([$alpha, $task]);

		$otherProjects = $this->createTable('Other projects');
		$otherProject = $this->relation($this->taskTableId, 'Other project', $otherProjects, [Column::RELATION_ON_TARGET_DELETE => 'restrict']);
		$gamma = $this->createTestRow($otherProjects)['id'];
		$read = $this->createTask('Read', [$otherProject => $gamma]);

		$refusal = $this->refusalOf(fn () => $this->rowService->deleteAllByTable($otherProjects, '', TableDeleteRelationMode::FollowAsAdmin));

		$this->assertSame('Nothing was deleted, because rows of "Tasks" link to the rows in column "Other project", which prevents deleting them.', $refusal->getMessage());
		$this->assertRowsExist([$gamma, $read]);
	}

	public function testAnUnlinkOnlyTableDeleteOnlyRemovesTheLinks(): void {
		$restricting = $this->relation($this->taskTableId, 'Project', $this->projectTableId, [Column::RELATION_ON_TARGET_DELETE => 'restrict']);
		$cascading = $this->relation($this->taskTableId, 'Projects', $this->projectTableId, [Column::RELATION_ON_TARGET_DELETE => 'cascade', Column::RELATION_MULTIPLE_ITEMS => true]);
		[$alpha, $beta] = [$this->createProject('Alpha'), $this->createProject('Beta')];
		$task = $this->createTask('Write', [$restricting => $alpha, $cascading => [$alpha, $beta]]);

		$this->rowService->deleteAllByTable($this->projectTableId, self::USER, TableDeleteRelationMode::UnlinkOnly);

		$this->assertRowsGone([$alpha, $beta]);
		$this->assertRowsExist([$task]);
		$this->assertSame([], $this->storedTargets($restricting, $task));
		$this->assertSame([], $this->storedTargets($cascading, $task));
	}

	private function refusalOf(callable $delete): RowDeleteRefusedError {
		try {
			$delete();
		} catch (RowDeleteRefusedError $e) {
			return $e;
		}
		$this->fail('The delete was not refused.');
	}

	/**
	 * @return array{int, list<int>} a project and the tasks pointing at it, which go when it goes
	 */
	private function createProjectWithCascadingTasks(int $taskCount): array {
		$project = $this->relation($this->taskTableId, 'Project', $this->projectTableId, [Column::RELATION_ON_TARGET_DELETE => 'cascade']);
		$alpha = $this->createProject('Alpha');
		$tasks = [];
		for ($i = 0; $i < $taskCount; $i++) {
			$tasks[] = $taskId = $this->createTestRow($this->taskTableId)['id'];
			$this->insertLink($taskId, $project, $alpha, null);
		}
		return [$alpha, $tasks];
	}

	/**
	 * @return list<int> rows of a table that each point at the next, cascading on delete
	 */
	private function createChain(int $links): array {
		$chainTableId = $this->createTable('Chain');
		$next = $this->relation($chainTableId, 'Next', $chainTableId, [Column::RELATION_ON_DELETE => 'cascade']);
		$rows = [];
		for ($i = 0; $i <= $links; $i++) {
			$rows[] = $this->createTestRow($chainTableId)['id'];
		}
		for ($i = 0; $i < $links; $i++) {
			$this->insertLink($rows[$i], $next, $rows[$i + 1], null);
		}
		return $rows;
	}

	/**
	 * @return array<string, true>
	 */
	private function multiple(bool $multiple): array {
		return $multiple ? [Column::RELATION_MULTIPLE_ITEMS => true] : [];
	}

	private function createTable(string $title): int {
		$tableId = $this->createTestTable(['title' => $title])['id'];
		$this->tableIds[] = $tableId;
		return $tableId;
	}

	private function createColumn(int $tableId, string $title, string $type, array $customSettings = []): int {
		$columnId = $this->createTestColumn($tableId, ['title' => $title, 'type' => $type, 'custom_settings' => json_encode($customSettings)])['id'];
		$this->columnIds[] = $columnId;
		return $columnId;
	}

	private function relation(int $tableId, string $title, int $targetId, array $settings, string $relationType = Column::RELATION_TYPE_TABLE): int {
		return $this->createColumn($tableId, $title, Column::TYPE_RELATION, [
			Column::RELATION_TYPE => $relationType,
			Column::RELATION_TARGET_ID => $targetId,
			Column::RELATION_LABEL_COLUMN => $this->projectName,
		] + $settings);
	}

	/**
	 * A view of the projects, of those with the name when one is given.
	 */
	private function createView(int $tableId, ?string $name): int {
		$filter = $name === null ? [] : [[['columnId' => $this->projectName, 'operator' => 'is-equal', 'value' => $name]]];
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('tables_views')->values([
			'table_id' => $qb->createNamedParameter($tableId, IQueryBuilder::PARAM_INT),
			'title' => $qb->createNamedParameter('Some projects'),
			'description' => $qb->createNamedParameter(''),
			'created_by' => $qb->createNamedParameter(self::USER),
			'created_at' => $qb->createNamedParameter(date('Y-m-d H:i:s')),
			'last_edit_by' => $qb->createNamedParameter(self::USER),
			'last_edit_at' => $qb->createNamedParameter(date('Y-m-d H:i:s')),
			'columns' => $qb->createNamedParameter(json_encode([$this->projectName])),
			'filter' => $qb->createNamedParameter(json_encode($filter)),
		])->executeStatement();
		return (int)$this->connection->lastInsertId('*PREFIX*tables_views');
	}

	private function createProject(string $name): int {
		$rowId = $this->createTestRow($this->projectTableId)['id'];
		$this->insertCellData($rowId, $this->projectName, $name);
		return $rowId;
	}

	/**
	 * @param array<int, int|list<int>> $targetsByColumn
	 */
	private function createTask(string $title, array $targetsByColumn): int {
		$rowId = $this->createTestRow($this->taskTableId)['id'];
		$this->insertCellData($rowId, $this->taskTitle, $title);
		foreach ($targetsByColumn as $columnId => $targets) {
			if (is_int($targets)) {
				$this->insertLink($rowId, $columnId, $targets, null);
				continue;
			}
			foreach ($targets as $position => $target) {
				$this->insertLink($rowId, $columnId, $target, $position);
			}
		}
		return $rowId;
	}

	private function insertLink(int $rowId, int $columnId, int $targetId, ?int $position): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('tables_row_cells_relation')->values([
			'row_id' => $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT),
			'column_id' => $qb->createNamedParameter($columnId, IQueryBuilder::PARAM_INT),
			'value' => $qb->createNamedParameter($targetId, IQueryBuilder::PARAM_INT),
			'position' => $qb->createNamedParameter($position, $position === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
			'last_edit_at' => $qb->createNamedParameter(date('Y-m-d H:i:s')),
			'last_edit_by' => $qb->createNamedParameter(self::USER),
		])->executeStatement();
	}

	/**
	 * @return list<int> the targets of the row in the column, in order
	 */
	private function storedTargets(int $columnId, int $rowId): array {
		$qb = $this->connection->getQueryBuilder();
		$result = $qb->select('value')
			->from('tables_row_cells_relation')
			->where($qb->expr()->eq('column_id', $qb->createNamedParameter($columnId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('row_id', $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT)))
			->orderBy('position')
			->executeQuery();
		$targets = array_map(intval(...), $result->fetchAll(\PDO::FETCH_COLUMN));
		$result->closeCursor();
		return $targets;
	}

	/**
	 * @param list<int> $rowIds
	 */
	private function assertRowsExist(array $rowIds): void {
		$this->assertEqualsCanonicalizing($rowIds, $this->existingRows($rowIds));
	}

	/**
	 * @param list<int> $rowIds
	 */
	private function assertRowsGone(array $rowIds): void {
		$this->assertSame([], $this->existingRows($rowIds));
		$qb = $this->connection->getQueryBuilder();
		$cells = $qb->select('id')
			->from('tables_row_cells_text')
			->where($qb->expr()->in('row_id', $qb->createNamedParameter($rowIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->executeQuery();
		$this->assertFalse($cells->fetchOne(), 'the cells of deleted rows are gone');
		$cells->closeCursor();
	}

	/**
	 * @param list<int> $rowIds
	 * @return list<int>
	 */
	private function existingRows(array $rowIds): array {
		$qb = $this->connection->getQueryBuilder();
		$result = $qb->select('id')
			->from('tables_row_sleeves')
			->where($qb->expr()->in('id', $qb->createNamedParameter($rowIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->executeQuery();
		$existing = array_map(intval(...), $result->fetchAll(\PDO::FETCH_COLUMN));
		$result->closeCursor();
		return $existing;
	}
}
