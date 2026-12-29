<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\ContextPageController;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\ConflictError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Service\GridWidgetTypes;
use OCA\Tables\Service\PageListService;
use OCA\Tables\Service\PageService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ContextPageControllerTest extends TestCase {
	private ContextPageController $controller;
	private PageService&MockObject $pageService;
	private PageListService&MockObject $pageListService;

	protected function setUp(): void {
		parent::setUp();
		$this->pageService = $this->createMock(PageService::class);
		$this->pageListService = $this->createMock(PageListService::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->controller = new ContextPageController(
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$l10n,
			'alice',
			$this->pageService,
			new GridWidgetTypes($l10n, $this->createMock(ISecureRandom::class)),
			$this->pageListService,
		);
	}

	/**
	 * @return array<string, array{0: string, 1: list<mixed>, 2: \Closure(ContextPageController): DataResponse}>
	 */
	public static function endpoints(): array {
		$widgets = [['type' => 'text', 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 6, 'gridHeight' => 2]];
		return [
			'show' => ['find', [7, 2], static fn (ContextPageController $controller) => $controller->show(7, 2)],
			'show by name' => ['findBySlug', [7, 'overview'], static fn (ContextPageController $controller) => $controller->showBySlug(7, 'overview')],
			'create' => ['createGridPage', [7, 'Overview', 'overview', 'star', 'At a glance'], static fn (ContextPageController $controller) => $controller->createGridPage(7, 'Overview', 'overview', 'star', 'At a glance')],
			'create list page' => ['createListPage', [7, 'Cases', 31, null, null, null], static fn (ContextPageController $controller) => $controller->createListPage(7, 'Cases', 31)],
			'update' => ['update', [7, 2, null, 'overview', '', null, $widgets, 4], static fn (ContextPageController $controller) => $controller->update(7, 2, null, 'overview', '', null, $widgets, 4)],
			'destroy' => ['delete', [7, 2], static fn (ContextPageController $controller) => $controller->destroy(7, 2)],
		];
	}

	/**
	 * @dataProvider endpoints
	 */
	public function testAnEndpointReturnsThePage(string $method, array $arguments, \Closure $call): void {
		$page = ['id' => 2, 'contextId' => 7, 'pageType' => 'grid', 'slug' => 'overview', 'title' => 'Overview', 'icon' => null, 'description' => null, 'widgets' => []];
		$this->pageService->expects($this->once())->method($method)->with(...$arguments)->willReturn($page);

		$response = $call($this->controller);

		$this->assertSame([Http::STATUS_OK, $page], [$response->getStatus(), $response->getData()]);
	}

	public static function errors(): array {
		$endpoints = self::endpoints();
		$cases = [
			'show' => [new NotFoundError('Page 9 does not belong to application 7'), Http::STATUS_NOT_FOUND],
		];
		foreach (['create', 'update', 'destroy'] as $endpoint) {
			$cases[$endpoint . ', bad request'] = [new BadRequestError('Widget 0 needs a type.'), Http::STATUS_BAD_REQUEST];
			$cases[$endpoint . ', not found'] = [new NotFoundError('Context does not exist'), Http::STATUS_NOT_FOUND];
		}
		$cases['update, saved by someone else'] = [new ConflictError('The page was changed by another save in the meantime.'), Http::STATUS_CONFLICT];
		$errors = [];
		foreach ($cases as $case => [$error, $status]) {
			[$method, , $call] = $endpoints[explode(',', $case)[0]];
			$errors[$case] = [$method, $call, $error, $status];
		}
		return $errors;
	}

	/**
	 * @dataProvider errors
	 */
	public function testAnErrorIsAnsweredWithItsStatus(string $method, \Closure $call, \Exception $error, int $status): void {
		$this->pageService->method($method)->willThrowException($error);

		$response = $call($this->controller);

		$this->assertSame($status, $response->getStatus());
		$this->assertArrayHasKey('message', $response->getData());
	}

	public function testABadRequestExplainsWhy(): void {
		$this->pageService->method('update')->willThrowException(new BadRequestError('Widget 0 needs a type.'));

		$this->assertSame('Widget 0 needs a type.', $this->controller->update(7, 2, null, null, null, null, [[]])->getData()['message']);
	}

	public function testTheListRouteSavesTheSettingsAsTheUser(): void {
		$settings = ['columns' => [3, 5], 'sort' => [['columnId' => 5, 'mode' => 'DESC']]];
		$page = ['id' => 2, 'contextId' => 7, 'pageType' => 'list', 'listSettings' => $settings + ['quickFilters' => [], 'opensDetail' => true], 'widgets' => []];
		$this->pageListService->expects($this->once())->method('setListSettings')->with(7, 2, $settings, 'alice')->willReturn($page);

		$response = $this->controller->updateListSettings(7, 2, $settings);

		$this->assertSame([Http::STATUS_OK, $page], [$response->getStatus(), $response->getData()]);
	}

	/**
	 * @return array<string, array{0: \Exception, 1: int}>
	 */
	public static function listErrors(): array {
		return [
			'invalid settings' => [new BadRequestError('Sort rule 0 sorts ASC or DESC.'), Http::STATUS_BAD_REQUEST],
			'a reader' => [new PermissionError('PermissionError: can not change the list of page 2'), Http::STATUS_FORBIDDEN],
			'another application' => [new NotFoundError('Page 2 does not belong to application 7'), Http::STATUS_NOT_FOUND],
		];
	}

	/**
	 * @dataProvider listErrors
	 */
	public function testTheListRouteAnswersAnErrorWithItsStatus(\Exception $error, int $status): void {
		$this->pageListService->method('setListSettings')->willThrowException($error);

		$response = $this->controller->updateListSettings(7, 2, ['opensDetail' => 'yes']);

		$this->assertSame($status, $response->getStatus());
		$this->assertArrayHasKey('message', $response->getData());
	}

	public function testWidgetTypesListsEveryType(): void {
		$response = $this->controller->widgetTypes();

		$this->assertSame(['header', 'text', 'data', 'tables', 'tabs'], array_column($response->getData(), 'type'));
		$this->assertSame('{}', json_encode($response->getData()[2]['settings']), 'a type without settings has an empty object');
		$this->assertIsArray($response->getData()[0]['settings']);
	}
}
