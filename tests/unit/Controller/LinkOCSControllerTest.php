<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\LinkOCSController;
use OCA\Tables\Db\Link;
use OCA\Tables\Db\Row2;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Service\LinkService;
use OCA\Tables\Service\RowService;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class LinkOCSControllerTest extends TestCase {
	private RowService&MockObject $rowService;
	private LinkService&MockObject $linkService;
	private LinkOCSController $controller;

	protected function setUp(): void {
		$this->rowService = $this->createMock(RowService::class);
		$this->linkService = $this->createMock(LinkService::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->controller = new LinkOCSController(
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$l10n,
			'alice',
			$this->rowService,
			$this->linkService,
		);
	}

	private function link(int $id): Link {
		$link = new Link();
		$link->setId($id);
		$link->setEnds('tables_row', '12', 'deck-card', '7');
		$link->setLinkType(Link::TYPE_RELATED);
		return $link;
	}

	public function testTheLinksOfARowInAViewAreListed(): void {
		$this->rowService->expects($this->once())->method('findInNode')->with(12, null, 3, 'alice')->willReturn(new Row2());
		$this->linkService->method('findForRow')->with(12, 'alice')->willReturn([$this->link(5)]);

		$response = $this->controller->getRowLinks('views', 3, 12);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertEquals([$this->link(5)->jsonSerialize()], $response->getData());
	}

	public function testARowTheNodeDoesNotShowIsNotFoundAndNothingIsTouched(): void {
		$this->rowService->method('findInNode')->willThrowException(new NotFoundError('not in this view'));
		$this->linkService->expects($this->never())->method('findForRow');
		$this->linkService->expects($this->never())->method('createForRow');
		$this->linkService->expects($this->never())->method('delete');

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->getRowLinks('views', 3, 12)->getStatus());
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->createRowLink('views', 3, 12, 'deck-card', '7')->getStatus());
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->deleteRowLink('views', 3, 12, 5)->getStatus());
	}

	public function testTheLinksOfARowAreCountedInsideTheNode(): void {
		$this->rowService->expects($this->once())->method('findInNode')->with(12, 4, null, 'alice')->willReturn(new Row2());
		$this->linkService->expects($this->once())->method('countForRow')->with(12, 'alice')->willReturn(3);

		$response = $this->controller->countRowLinks('tables', 4, 12);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['count' => 3], $response->getData());
	}

	public function testARowTheNodeDoesNotShowHasNoCount(): void {
		$this->rowService->method('findInNode')->willThrowException(new NotFoundError('not in this view'));
		$this->linkService->expects($this->never())->method('countForRow');

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->countRowLinks('views', 3, 12)->getStatus());
	}

	public function testALinkIsCreatedOnTheRowOfTheTable(): void {
		$this->rowService->expects($this->once())->method('findInNode')->with(12, 4, null, 'alice')->willReturn(new Row2());
		$this->linkService->expects($this->once())->method('createForRow')
			->with(12, 'mail-message', '<a@example.org>', Link::TYPE_CORRESPONDENCE, 'first reply', 'alice')
			->willReturn($this->link(9));

		$response = $this->controller->createRowLink('tables', 4, 12, 'mail-message', '<a@example.org>', Link::TYPE_CORRESPONDENCE, 'first reply');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(9, $response->getData()['id']);
	}

	public function testAPickedUrlIsLinkedAndAnUnknownOneIsABadRequest(): void {
		$this->rowService->method('findInNode')->willReturn(new Row2());
		$this->linkService->expects($this->never())->method('createForRow');
		$this->linkService->expects($this->exactly(2))->method('createForRowFromUrl')
			->with(12, $this->anything(), Link::TYPE_ATTACHMENT, null, 'alice')
			->willReturnCallback(fn (int $rowId, string $url) => $url === 'https://cloud/f/40'
				? $this->link(10)
				: throw new BadRequestError('The URL does not name an object Tables can link'));

		$linked = $this->controller->createRowLink('tables', 4, 12, '', '', Link::TYPE_ATTACHMENT, null, 'https://cloud/f/40');
		$unknown = $this->controller->createRowLink('tables', 4, 12, '', '', Link::TYPE_ATTACHMENT, null, 'https://example.org');

		$this->assertSame([Http::STATUS_OK, 10], [$linked->getStatus(), $linked->getData()['id']]);
		$this->assertSame(Http::STATUS_BAD_REQUEST, $unknown->getStatus());
	}

	public function testTheRowsLinkingToAnObjectAreListedAndAnUnopenableObjectIsNotFound(): void {
		$this->linkService->expects($this->exactly(2))->method('findToObject')
			->willReturnCallback(fn (string $type, string $id, string $userId) => $id === '40'
				? [$this->link(11)]
				: throw new NotFoundError('cannot be opened'));

		$listed = $this->controller->getLinksToObject('file', '40');
		$hidden = $this->controller->getLinksToObject('file', '41');

		$this->assertSame([Http::STATUS_OK, 11], [$listed->getStatus(), $listed->getData()[0]['id']]);
		$this->assertSame(Http::STATUS_NOT_FOUND, $hidden->getStatus());
	}

	public function testRemovingNamesTheRowAndAReaderIsRefused(): void {
		$this->rowService->method('findInNode')->willReturn(new Row2());
		$this->linkService->expects($this->exactly(2))->method('delete')
			->with(5, 'alice', 12)
			->willReturnOnConsecutiveCalls($this->link(5), $this->throwException(new PermissionError('read only')));

		$this->assertSame(Http::STATUS_OK, $this->controller->deleteRowLink('tables', 4, 12, 5)->getStatus());
		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->deleteRowLink('tables', 4, 12, 5)->getStatus());
	}
}
