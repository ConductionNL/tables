<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\Share;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Model\FormConfig;
use OCA\Tables\Model\RowDataInput;
use OCA\Tables\Service\PageService;
use OCA\Tables\Service\PublicFormService;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\ShareService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PublicFormServiceTest extends TestCase {
	private PageMapper&MockObject $pageMapper;
	private ColumnMapper&MockObject $columnMapper;
	private PageService&MockObject $pageService;
	private RowService&MockObject $rowService;
	private ShareService&MockObject $shareService;
	private IAppConfig&MockObject $appConfig;
	private PublicFormService $service;

	protected function setUp(): void {
		$this->pageMapper = $this->createMock(PageMapper::class);
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->pageService = $this->createMock(PageService::class);
		$this->rowService = $this->createMock(RowService::class);
		$this->shareService = $this->createMock(ShareService::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->service = new PublicFormService($this->pageMapper, $this->columnMapper, $this->pageService, $this->rowService, $this->shareService, $this->appConfig);
	}

	public function testPublicFormsAreOffUnlessTheAdminTurnsThemOn(): void {
		$this->appConfig->expects($this->once())->method('getValueBool')
			->with('tables', PublicFormService::CONFIG_KEY, false)
			->willReturn(false);

		$this->assertFalse($this->service->isEnabled());
	}

	public function testASubmitCreatesOneRowInTheFormsTableFromTheFormsColumns(): void {
		$this->enable(true);
		$this->pageMapper->method('findById')->with(12)->willReturn($this->formPage());
		$this->pageService->method('assertTableNodeOfApplication')->with(4, 30)->willReturn(7);

		$created = null;
		$this->rowService->expects($this->once())->method('create')
			->willReturnCallback(function (?int $tableId, ?int $viewId, RowDataInput $data) use (&$created): Row2 {
				$created = [$tableId, $viewId, iterator_to_array($data)];
				return new Row2();
			});

		$this->service->submit($this->share('page', true), ['5' => 'Ann', '9' => 'Question']);

		$this->assertSame([7, null, [['columnId' => 5, 'value' => 'Ann'], ['columnId' => 9, 'value' => 'Question']]], $created);
	}

	public function testAColumnTheFormDoesNotListIsRefused(): void {
		$this->enable(true);
		$this->pageMapper->method('findById')->willReturn($this->formPage());
		$this->pageService->method('assertTableNodeOfApplication')->willReturn(7);
		$this->rowService->expects($this->never())->method('create');

		$this->expectException(BadRequestError::class);
		$this->service->submit($this->share('page', true), ['5' => 'Ann', '6' => 'not on the form']);
	}

	public function testTurnedOffPublicFormsAreNotFound(): void {
		$this->enable(false);
		$this->rowService->expects($this->never())->method('create');

		$this->expectException(NotFoundError::class);
		$this->service->submit($this->share('page', true), ['5' => 'Ann']);
	}

	public function testATableShareIsNotAPublicForm(): void {
		$this->enable(true);
		$this->rowService->expects($this->never())->method('create');

		$this->expectException(NotFoundError::class);
		$this->service->submit($this->share('table', true), ['5' => 'Ann']);
	}

	public function testALinkWithoutCreatePermissionCannotSubmit(): void {
		$this->enable(true);
		$this->rowService->expects($this->never())->method('create');

		$this->expectException(PermissionError::class);
		$this->service->submit($this->share('page', false), ['5' => 'Ann']);
	}

	public function testAGonePageIsNotFound(): void {
		$this->enable(true);
		$this->pageMapper->method('findById')->willThrowException(new DoesNotExistException('gone'));
		$this->rowService->expects($this->never())->method('create');

		$this->expectException(NotFoundError::class);
		$this->service->submit($this->share('page', true), ['5' => 'Ann']);
	}

	public function testAPageThatIsNoFormIsNotFound(): void {
		$this->enable(true);
		$page = $this->formPage();
		$page->setPageType(Page::TYPE_DETAIL);
		$this->pageMapper->method('findById')->willReturn($page);
		$this->rowService->expects($this->never())->method('create');

		$this->expectException(NotFoundError::class);
		$this->service->submit($this->share('page', true), ['5' => 'Ann']);
	}

	public function testAFormPageIsSharedForSubmittingOnly(): void {
		$this->enable(true);
		$this->pageService->method('find')->with(4, 12)->willReturn(['pageType' => Page::TYPE_FORM]);
		$this->pageMapper->method('findById')->with(12)->willReturn($this->formPage());
		$share = new Share();
		$this->shareService->expects($this->once())->method('createFormLinkShare')->with(12, 'secret')->willReturn($share);

		$this->assertSame($share, $this->service->share(4, 12, 'secret'));
	}

	public function testAPageThatIsNoFormIsNotShared(): void {
		$this->enable(true);
		$this->pageService->method('find')->willReturn(['pageType' => Page::TYPE_GRID]);
		$this->shareService->expects($this->never())->method('createFormLinkShare');

		$this->expectException(NotFoundError::class);
		$this->service->share(4, 12, null);
	}

	public function testNothingIsSharedWhilePublicFormsAreOff(): void {
		$this->enable(false);
		$this->pageService->expects($this->never())->method('find');
		$this->shareService->expects($this->never())->method('createFormLinkShare');

		$this->expectException(NotFoundError::class);
		$this->service->share(4, 12, null);
	}

	public function testAFormWithARelationColumnIsNotShared(): void {
		$this->enable(true);
		$this->pageService->method('find')->willReturn(['pageType' => Page::TYPE_FORM]);
		$this->pageMapper->method('findById')->willReturn($this->formPage());
		$this->columnMapper->method('findAll')->with([5, 9])->willReturn([$this->column(5, Column::TYPE_TEXT, 'line'), $this->column(9, Column::TYPE_RELATION, '')]);
		$this->shareService->expects($this->never())->method('createFormLinkShare');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Column 9 cannot be on a public form');
		$this->service->share(4, 12, null);
	}

	public function testALinkColumnAddedAfterSharingRefusesTheSubmit(): void {
		$this->enable(true);
		$this->pageMapper->method('findById')->willReturn($this->formPage());
		$this->pageService->method('assertTableNodeOfApplication')->willReturn(7);
		$this->columnMapper->method('findAll')->willReturn([$this->column(5, Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINK)]);
		$this->rowService->expects($this->never())->method('create');

		$this->expectException(BadRequestError::class);
		$this->service->submit($this->share('page', true), ['5' => 'https://example.com']);
	}

	private function column(int $id, string $type, string $subtype): Column {
		$column = new Column();
		$column->setId($id);
		$column->setType($type);
		$column->setSubtype($subtype);
		return $column;
	}

	private function enable(bool $enabled): void {
		$this->appConfig->method('getValueBool')->willReturn($enabled);
	}

	private function share(string $nodeType, bool $canCreate): Share {
		$share = new Share();
		$share->setNodeType($nodeType);
		$share->setNodeId(12);
		$share->setPermissionCreate($canCreate);
		return $share;
	}

	private function formPage(): Page {
		$page = new Page();
		$page->setContextId(4);
		$page->setPageType(Page::TYPE_FORM);
		$page->setNodeRelId(30);
		$page->setFormConfig(FormConfig::createFromInputArray(['steps' => [['columns' => [5]], ['columns' => [9]]]])->toJson());
		return $page;
	}
}
