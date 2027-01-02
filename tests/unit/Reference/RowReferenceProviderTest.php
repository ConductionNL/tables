<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Reference;

use OCA\Tables\AppInfo\Application as AppInfo;
use OCA\Tables\Db\Application;
use OCA\Tables\Db\ApplicationNodeRelation;
use OCA\Tables\Db\ApplicationNodeRelationMapper;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\Table;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Reference\RowReferenceProvider;
use OCA\Tables\Service\ApplicationService;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\PageService;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\TableService;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RowReferenceProviderTest extends TestCase {
	private const LINK = 'https://cloud.test/apps/tables/#/application/4/page/9/row/31';

	private ApplicationService&MockObject $contextService;
	private PageService&MockObject $pageService;
	private ApplicationNodeRelationMapper&MockObject $relationMapper;
	private RowService&MockObject $rowService;
	private TableService&MockObject $tableService;
	private ColumnService&MockObject $columnService;
	private IURLGenerator&MockObject $urlGenerator;
	private IUserManager&MockObject $userManager;
	private IL10N&MockObject $l10n;

	protected function setUp(): void {
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->urlGenerator->method('getAbsoluteURL')->willReturnCallback(static fn (string $path): string => 'https://cloud.test' . $path);
		$this->urlGenerator->method('imagePath')->willReturn('/apps/tables/img/app-dark.svg');
		$this->contextService = $this->createMock(ApplicationService::class);
		$this->pageService = $this->createMock(PageService::class);
		$this->relationMapper = $this->createMock(ApplicationNodeRelationMapper::class);
		$this->rowService = $this->createMock(RowService::class);
		$this->tableService = $this->createMock(TableService::class);
		$this->columnService = $this->createMock(ColumnService::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->userManager->method('getDisplayName')->willReturnCallback(static fn (string $uid): ?string => ['bob' => 'Bob Builder'][$uid] ?? null);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => 'NL ' . vsprintf($text, $parameters));
	}

	public function testOnlyTheRowAddressOfAnApplicationPageMatches(): void {
		$provider = $this->provider('alice');

		$this->assertTrue($provider->matchReference(self::LINK));
		$this->assertTrue($provider->matchReference('https://cloud.test/index.php/apps/tables/#/application/4/page/9/row/31'));
		$this->assertFalse($provider->matchReference('https://cloud.test/apps/tables/#/table/3'));
		$this->assertFalse($provider->matchReference('https://cloud.test/apps/tables/#/application/4/page/9'));
		$this->assertFalse($provider->matchReference('https://other.test/apps/tables/#/application/4/page/9/row/31'));
		$this->assertFalse($this->provider(null)->matchReference(self::LINK));
	}

	public function testTheRowOfADetailPageResolvesToItsTitleAndTable(): void {
		$this->detailPage();
		$this->rowService->expects($this->once())->method('findInNode')->with(31, 12, null, 'alice')->willReturn($this->row());

		$reference = $this->provider('alice')->resolveReference(self::LINK);

		$this->assertNotNull($reference);
		$this->assertSame('Broken street light', $reference->getTitle());
		$this->assertSame('💡 Reports', $reference->getDescription());
		$this->assertSame('tables_link', $reference->getRichObjectType());
		$object = $reference->getRichObject();
		$this->assertSame(['row', 31, 'Reports', 'bob', 'Bob Builder'], [$object['type'], $object['rowId'], $object['tableTitle'], $object['ownership'], $object['ownerDisplayName']]);
	}

	public function testARowWithoutATitleIsNamedByItsIdInTheUsersLanguageAndAGoneOwnerByTheirId(): void {
		$this->detailPage();
		$row = new Row2();
		$row->setId(31);
		$row->setCreatedBy('gone');
		$row->setData([['columnId' => 1, 'value' => 4]]);
		$this->rowService->method('findInNode')->willReturn($row);

		$reference = $this->provider('alice')->resolveReference(self::LINK);

		$this->assertSame('NL Row 31', $reference?->getTitle());
		$this->assertSame('gone', $reference?->getRichObject()['ownerDisplayName']);
	}

	public function testADetailPageWhoseNodeBelongsToAnotherApplicationHasNoPreview(): void {
		$this->detailPage(contextId: 5);
		$this->rowService->expects($this->never())->method('findInNode');

		$this->assertNull($this->provider('alice')->resolveReference(self::LINK));
	}

	public function testADetailPageOnAViewNodeHasNoPreview(): void {
		$this->detailPage(nodeType: AppInfo::NODE_TYPE_VIEW);
		$this->rowService->expects($this->never())->method('findInNode');

		$this->assertNull($this->provider('alice')->resolveReference(self::LINK));
	}

	public function testARowTheUserMayNotReadHasNoPreview(): void {
		$this->detailPage();
		$this->rowService->method('findInNode')->willThrowException(new NotFoundError('Row not found.'));
		$this->tableService->expects($this->never())->method('find');

		$this->assertNull($this->provider('carol')->resolveReference(self::LINK));
	}

	public function testAnApplicationTheUserMayNotOpenHasNoPreview(): void {
		$this->contextService->method('findById')->willThrowException(new NotFoundError('no access'));
		$this->rowService->expects($this->never())->method('findInNode');

		$this->assertNull($this->provider('carol')->resolveReference(self::LINK));
	}

	public function testADetailPageHiddenFromTheUsersGroupsHasNoPreview(): void {
		$this->contextService->method('findById')->willReturn(new Application());
		$this->pageService->expects($this->once())->method('find')->with(4, 9, 'carol')->willThrowException(new NotFoundError('Page 9 does not exist'));
		$this->rowService->expects($this->never())->method('findInNode');

		$this->assertNull($this->provider('carol')->resolveReference(self::LINK));
	}

	public function testAGridPageAddressHasNoRowPreview(): void {
		$this->contextService->method('findById')->willReturn(new Application());
		$this->pageService->method('find')->willReturn(['pageType' => Page::TYPE_GRID, 'nodeRelId' => null]);
		$this->rowService->expects($this->never())->method('findInNode');

		$this->assertNull($this->provider('alice')->resolveReference(self::LINK));
	}

	private function provider(?string $userId): RowReferenceProvider {
		return new RowReferenceProvider(
			$this->urlGenerator,
			$this->contextService,
			$this->pageService,
			$this->relationMapper,
			$this->rowService,
			$this->tableService,
			$this->columnService,
			$this->userManager,
			$this->l10n,
			$this->createMock(LoggerInterface::class),
			$userId,
		);
	}

	private function detailPage(int $contextId = 4, int $nodeType = AppInfo::NODE_TYPE_TABLE): void {
		$this->contextService->method('findById')->with(4)->willReturn(new Application());
		$this->pageService->method('find')->with(4, 9, 'alice')->willReturn(['pageType' => Page::TYPE_DETAIL, 'nodeRelId' => 7]);
		$relation = new ApplicationNodeRelation();
		$relation->setContextId($contextId);
		$relation->setNodeId(12);
		$relation->setNodeType($nodeType);
		$this->relationMapper->method('findById')->with(7)->willReturn($relation);
		$table = new Table();
		$table->setTitle('Reports');
		$table->setEmoji('💡');
		$this->tableService->method('find')->willReturn($table);
		$number = new Column();
		$number->setId(1);
		$number->setType('number');
		$line = new Column();
		$line->setId(2);
		$line->setType('text');
		$line->setSubtype('line');
		$this->columnService->method('findAllByTable')->with(12, 'alice')->willReturn([$number, $line]);
	}

	private function row(): Row2 {
		$row = new Row2();
		$row->setId(31);
		$row->setCreatedBy('bob');
		$row->setData([['columnId' => 1, 'value' => 4], ['columnId' => 2, 'value' => ' Broken street light ']]);
		return $row;
	}
}
