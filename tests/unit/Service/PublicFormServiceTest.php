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
use OCA\Tables\Service\PermissionsService;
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
	private PermissionsService&MockObject $permissionsService;
	private PublicFormService $service;

	protected function setUp(): void {
		$this->pageMapper = $this->createMock(PageMapper::class);
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->pageService = $this->createMock(PageService::class);
		$this->rowService = $this->createMock(RowService::class);
		$this->shareService = $this->createMock(ShareService::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->permissionsService = $this->createMock(PermissionsService::class);
		$this->permissionsService->method('canManageContextById')->willReturnCallback(
			static fn (int $contextId, ?string $userId): bool => $contextId === 4 && $userId === 'alice',
		);
		$this->service = new PublicFormService($this->pageMapper, $this->columnMapper, $this->pageService, $this->rowService, $this->shareService, $this->appConfig, $this->permissionsService);
	}

	public function testALinkWhoseCreatorNoLongerManagesTheApplicationDoesNotSubmit(): void {
		$this->enable(true);
		$this->pageMapper->method('findById')->willReturn($this->formPage());
		$this->pageService->method('assertTableNodeOfApplication')->willReturn(7);
		$this->columnMapper->method('findAll')->willReturn([$this->column(5, Column::TYPE_TEXT, 'line')]);
		$this->rowService->expects($this->never())->method('create');
		$share = $this->share('page', true);
		$share->setSender('bob');

		$this->expectException(NotFoundError::class);
		$this->service->submit($share, ['5' => 'Ann']);
	}

	public function testALinkWhoseCreatorNoLongerManagesTheApplicationShowsNoForm(): void {
		$this->enable(true);
		$this->pageMapper->method('findById')->willReturn($this->formPage());
		$this->columnMapper->method('findAll')->willReturn([$this->column(5, Column::TYPE_TEXT, 'line')]);
		$share = $this->share('page', true);
		$share->setSender('bob');

		$this->expectException(NotFoundError::class);
		$this->service->publicForm($share);
	}

	public function testALinkWithoutCreatorShowsNoForm(): void {
		$this->enable(true);
		$this->pageMapper->method('findById')->willReturn($this->formPage());
		$share = $this->share('page', true);
		$share->setSender('');

		$this->expectException(NotFoundError::class);
		$this->service->publicForm($share);
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function columnsAVisitorCannotFill(): array {
		return [
			'file' => [Column::TYPE_FILE, ''],
			'contact' => [Column::TYPE_TEXT, Column::SUBTYPE_TEXT_CONTACT],
			'calendar item' => [Column::TYPE_TEXT, Column::SUBTYPE_TEXT_CALENDAR],
			'tag' => [Column::TYPE_TAG, ''],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('columnsAVisitorCannotFill')]
	public function testAFormWithAColumnAVisitorCannotFillIsNotShared(string $type, string $subtype): void {
		$this->enable(true);
		$this->pageService->method('find')->willReturn(['pageType' => Page::TYPE_FORM]);
		$this->pageMapper->method('findById')->willReturn($this->formPage());
		$this->columnMapper->method('findAll')->willReturn([$this->column(5, Column::TYPE_TEXT, 'line'), $this->column(9, $type, $subtype)]);
		$this->shareService->expects($this->never())->method('createFormLinkShare');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The field "Field 9" cannot be on a public form');
		$this->service->share(4, 12, null);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('columnsAVisitorCannotFill')]
	public function testAColumnAVisitorCannotFillAddedAfterSharingIsNotOfferedAndTheFormStaysSubmittable(string $type, string $subtype): void {
		$this->enable(true);
		$this->pageMapper->method('findById')->willReturn($this->formPage());
		$this->pageService->method('assertTableNodeOfApplication')->willReturn(7);
		$this->columnMapper->method('findAll')->willReturn([$this->column(5, Column::TYPE_TEXT, 'line'), $this->column(9, $type, $subtype)]);

		$form = $this->service->publicForm($this->share('page', true));
		$this->assertSame([5], array_column($form['columns'], 'id'));

		$this->rowService->expects($this->once())->method('create')->willReturn(new Row2());
		$this->service->submit($this->share('page', true), ['5' => 'Ann']);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('columnsAVisitorCannotFill')]
	public function testAValueForAColumnAVisitorCannotFillIsRefused(string $type, string $subtype): void {
		$this->enable(true);
		$this->pageMapper->method('findById')->willReturn($this->formPage());
		$this->pageService->method('assertTableNodeOfApplication')->willReturn(7);
		$this->columnMapper->method('findAll')->willReturn([$this->column(5, Column::TYPE_TEXT, 'line'), $this->column(9, $type, $subtype)]);
		$this->rowService->expects($this->never())->method('create');

		$this->expectException(BadRequestError::class);
		$this->service->submit($this->share('page', true), ['5' => 'Ann', '9' => '717']);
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
		$this->columnMapper->method('findAll')->with([5, 9])->willReturn([$this->column(9, Column::TYPE_TEXT, 'long'), $this->column(5, Column::TYPE_TEXT, 'line')]);

		$created = null;
		$this->rowService->expects($this->once())->method('create')
			->willReturnCallback(function (?int $tableId, ?int $viewId, RowDataInput $data) use (&$created): Row2 {
				$created = [$tableId, $viewId, iterator_to_array($data)];
				return new Row2();
			});

		$this->service->submit($this->share('page', true), ['5' => 'Ann', '9' => 'Question']);

		$this->assertSame([7, null, [['columnId' => 5, 'value' => 'Ann'], ['columnId' => 9, 'value' => 'Question']]], $created);
	}

	public function testTextInANumberFieldIsRefused(): void {
		$this->enable(true);
		$this->pageMapper->method('findById')->willReturn($this->formPage());
		$this->pageService->method('assertTableNodeOfApplication')->willReturn(7);
		$amount = $this->column(9, Column::TYPE_NUMBER, '');
		$amount->setTitle('Amount');
		$this->columnMapper->method('findAll')->willReturn([$this->column(5, Column::TYPE_TEXT, 'line'), $amount]);
		$this->rowService->expects($this->never())->method('create');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('"Amount" needs a number');
		$this->service->submit($this->share('page', true), ['5' => 'Ann', '9' => 'twelve']);
	}

	public function testANumberOrAnEmptyNumberFieldIsTaken(): void {
		$this->enable(true);
		$this->pageMapper->method('findById')->willReturn($this->formPage());
		$this->pageService->method('assertTableNodeOfApplication')->willReturn(7);
		$this->columnMapper->method('findAll')->willReturn([$this->column(5, Column::TYPE_NUMBER, ''), $this->column(9, Column::TYPE_NUMBER, '')]);
		$this->rowService->expects($this->once())->method('create')->willReturn(new Row2());

		$this->service->submit($this->share('page', true), ['5' => '12.5', '9' => '']);
	}

	public function testAColumnTheFormDoesNotListIsRefused(): void {
		$this->enable(true);
		$this->pageMapper->method('findById')->willReturn($this->formPage());
		$this->pageService->method('assertTableNodeOfApplication')->willReturn(7);
		$this->columnMapper->method('findAll')->willReturn([$this->column(5, Column::TYPE_TEXT, 'line'), $this->column(9, Column::TYPE_TEXT, 'long')]);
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
		$this->expectExceptionMessage('The field "Field 9" cannot be on a public form');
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
		$column->setTitle('Field ' . $id);
		return $column;
	}

	public function testAFormWithoutAMandatoryColumnOfItsTableIsNotShared(): void {
		$this->enable(true);
		$this->pageService->method('find')->willReturn(['pageType' => Page::TYPE_FORM]);
		$this->pageMapper->method('findById')->willReturn($this->formPage());
		$this->pageService->method('assertTableNodeOfApplication')->with(4, 30)->willReturn(7);
		$this->columnMapper->method('findAll')->willReturn([$this->column(5, Column::TYPE_TEXT, 'line'), $this->column(9, Column::TYPE_TEXT, 'line')]);
		$this->pageService->expects($this->once())->method('assertColumnsOfTable')
			->with($this->callback(static fn (FormConfig $form): bool => $form->getColumnIds() === [5, 9]), 7)
			->willThrowException(new BadRequestError('The form leaves out mandatory columns, so it could never be submitted: Field 11.'));
		$this->shareService->expects($this->never())->method('createFormLinkShare');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Field 11');
		$this->service->share(4, 12, null);
	}

	public function testAnExistingLinkWhoseTableGotAMandatoryColumnStillShowsTheForm(): void {
		$this->enable(true);
		$this->pageMapper->method('findById')->willReturn($this->formPage());
		$this->columnMapper->method('findAll')->willReturn([$this->column(5, Column::TYPE_TEXT, 'line'), $this->column(9, Column::TYPE_TEXT, 'line')]);
		$mandatory = $this->column(11, Column::TYPE_TEXT, 'line');
		$mandatory->setMandatory(true);
		$this->columnMapper->method('findAllByTable')->willReturn([$mandatory]);

		$this->assertSame([5, 9], array_column($this->service->publicForm($this->share('page', true))['columns'], 'id'));
	}

	public function testThePublicFormCarriesTheStepsAndOnlyTheInputSettingsOfItsColumnsInOrder(): void {
		$this->enable(true);
		$page = $this->formPage();
		$page->setTitle('Ask a question');
		$this->pageMapper->method('findById')->willReturn($page);
		$second = $this->column(9, Column::TYPE_TEXT, 'long');
		$second->setCreatedBy('alice');
		$second->setTableId(7);
		$this->columnMapper->method('findAll')->willReturn([$second, $this->column(5, Column::TYPE_TEXT, 'line')]);

		$form = $this->service->publicForm($this->share('page', true));

		$this->assertSame('Ask a question', $form['title']);
		$this->assertCount(2, $form['form']['steps']);
		$this->assertSame([5, 9], array_column($form['columns'], 'id'));
		foreach ($form['columns'] as $column) {
			$this->assertArrayNotHasKey('createdBy', $column);
			$this->assertArrayNotHasKey('tableId', $column);
			$this->assertArrayNotHasKey('usergroupDefault', $column);
		}
	}

	public function testAUserColumnKeepsTheFormFromBeingShown(): void {
		$this->enable(true);
		$this->pageMapper->method('findById')->willReturn($this->formPage());
		$this->columnMapper->method('findAll')->willReturn([$this->column(5, Column::TYPE_USERGROUP, '')]);

		$this->expectException(BadRequestError::class);
		$this->service->publicForm($this->share('page', true));
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function storedFormsThatNoLongerValidate(): array {
		return [
			'not json' => ['{steps'],
			'no steps' => ['{"steps":"none"}'],
			'no columns' => ['{"steps":[{"columns":[]}]}'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('storedFormsThatNoLongerValidate')]
	public function testAStoredFormThatNoLongerValidatesShowsNoForm(string $formJson): void {
		$this->enable(true);
		$page = $this->formPage();
		$page->setFormConfig($formJson);
		$this->pageMapper->method('findById')->willReturn($page);
		$this->columnMapper->method('findAll')->willReturn([$this->column(5, Column::TYPE_TEXT, 'line')]);

		$this->expectException(NotFoundError::class);
		$this->service->publicForm($this->share('page', true));
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('storedFormsThatNoLongerValidate')]
	public function testAStoredFormThatNoLongerValidatesTakesNoSubmit(string $formJson): void {
		$this->enable(true);
		$page = $this->formPage();
		$page->setFormConfig($formJson);
		$this->pageMapper->method('findById')->willReturn($page);
		$this->pageService->method('assertTableNodeOfApplication')->willReturn(7);
		$this->columnMapper->method('findAll')->willReturn([$this->column(5, Column::TYPE_TEXT, 'line')]);
		$this->rowService->expects($this->never())->method('create');

		$this->expectException(NotFoundError::class);
		$this->service->submit($this->share('page', true), ['5' => 'Ann']);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('storedFormsThatNoLongerValidate')]
	public function testAStoredFormThatNoLongerValidatesIsNotShared(string $formJson): void {
		$this->enable(true);
		$page = $this->formPage();
		$page->setFormConfig($formJson);
		$this->pageService->method('find')->willReturn(['pageType' => Page::TYPE_FORM]);
		$this->pageMapper->method('findById')->willReturn($page);
		$this->shareService->expects($this->never())->method('createFormLinkShare');

		$this->expectException(BadRequestError::class);
		$this->service->share(4, 12, null);
	}

	public function testATableShareShowsNoPublicForm(): void {
		$this->enable(true);

		$this->expectException(NotFoundError::class);
		$this->service->publicForm($this->share('table', true));
	}

	private function enable(bool $enabled): void {
		$this->appConfig->method('getValueBool')->willReturn($enabled);
	}

	private function share(string $nodeType, bool $canCreate): Share {
		$share = new Share();
		$share->setNodeType($nodeType);
		$share->setNodeId(12);
		$share->setPermissionCreate($canCreate);
		$share->setSender('alice');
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
