<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use DateTimeImmutable;
use OCA\Tables\Db\Link;
use OCA\Tables\Db\LinkMapper;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Link\LinkTargets;
use OCA\Tables\Service\LinkService;
use OCA\Tables\Service\PermissionsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class LinkServiceTest extends TestCase {
	private LinkMapper&MockObject $linkMapper;
	private Row2Mapper&MockObject $rowMapper;
	private PermissionsService&MockObject $permissionsService;
	private LinkTargets&MockObject $linkTargets;
	private LinkService $service;

	protected function setUp(): void {
		$this->linkMapper = $this->createMock(LinkMapper::class);
		$this->rowMapper = $this->createMock(Row2Mapper::class);
		$this->rowMapper->method('getTableIdForRow')->willReturnMap([[12, 3]]);
		$this->permissionsService = $this->createMock(PermissionsService::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('now')->willReturn(new DateTimeImmutable('2026-12-18 10:00:00'));
		$this->linkTargets = $this->createMock(LinkTargets::class);
		$this->service = new LinkService($this->linkMapper, $this->rowMapper, $this->permissionsService, $timeFactory, $this->linkTargets);
	}

	private function grant(bool $read, bool $update): void {
		$this->permissionsService->method('canReadRowsByElementId')->with(3, 'table', 'alice')->willReturn($read);
		$this->permissionsService->method('canUpdateRowsByTableId')->with(3, 'alice')->willReturn($update);
	}

	public function testAReaderListsTheLinksOfARow(): void {
		$this->grant(true, false);
		$link = new Link();
		$this->linkMapper->expects($this->once())->method('findBySource')->with('tables_row', '12')->willReturn([$link]);

		$this->assertSame([$link], $this->service->findForRow(12, 'alice'));
	}

	public function testAReaderGetsAUrlOnlyForTheEndsTheyMayOpen(): void {
		$this->grant(true, false);
		$open = new Link();
		$open->setTargetType('file');
		$open->setTargetId('40');
		$closed = new Link();
		$closed->setTargetType('mail-message');
		$closed->setTargetId('<a@example.org>');
		$this->linkMapper->method('findBySource')->willReturn([$open, $closed]);
		$this->linkTargets->expects($this->exactly(2))->method('openUrl')
			->willReturnCallback(fn (string $type, string $id, string $userId) => $type === 'file' && $userId === 'alice' ? 'https://cloud/f/40' : null);

		$links = $this->service->findForRow(12, 'alice');

		$this->assertSame('https://cloud/f/40', $links[0]->jsonSerialize()['url']);
		$this->assertNull($links[1]->jsonSerialize()['url']);
		$this->assertSame(2, count($links), 'a link the reader cannot open is listed, with its summary and without a URL');
	}

	public function testTheCountIsTheNumberOfLinksTheReaderIsShown(): void {
		$this->grant(true, false);
		$this->linkMapper->expects($this->once())->method('findBySource')->with('tables_row', '12')->willReturn([new Link(), new Link()]);

		$this->assertSame(2, $this->service->countForRow(12, 'alice'));
	}

	private function rowLink(string $sourceId, string $targetId): Link {
		$link = new Link();
		$link->setEnds('tables_row', $sourceId, 'tables_row', $targetId);
		return $link;
	}

	public function testARowListsTheRowsThatLinkToItWithAUrlToTheirRow(): void {
		$this->grant(true, false);
		$outgoing = $this->rowLink('12', '30');
		$incoming = $this->rowLink('31', '12');
		$this->linkMapper->expects($this->once())->method('findBySource')->with('tables_row', '12')->willReturn([$outgoing]);
		$this->linkMapper->expects($this->once())->method('findByTarget')->with('tables_row', '12')->willReturn([$incoming]);
		$this->linkTargets->method('openUrl')
			->willReturnCallback(fn (string $type, string $id, string $userId) => 'https://cloud/row/' . $id);

		$links = $this->service->findForRow(12, 'alice');

		$this->assertSame([$outgoing, $incoming], $links);
		$this->assertSame(['outgoing', 'https://cloud/row/30'], [$links[0]->jsonSerialize()['direction'], $links[0]->jsonSerialize()['url']]);
		$this->assertSame(['incoming', 'https://cloud/row/31'], [$links[1]->jsonSerialize()['direction'], $links[1]->jsonSerialize()['url']], 'an incoming link opens the object it starts at');
	}

	public function testALinkFromAnObjectTheReaderCannotOpenIsHiddenAndNotCounted(): void {
		$this->grant(true, false);
		$hidden = $this->rowLink('31', '12');
		$shown = $this->rowLink('32', '12');
		$this->linkMapper->method('findBySource')->willReturn([]);
		$this->linkMapper->method('findByTarget')->willReturn([$hidden, $shown]);
		$this->linkTargets->method('openUrl')
			->willReturnCallback(fn (string $type, string $id, string $userId) => $id === '32' ? 'https://cloud/row/32' : null);

		$this->assertSame([$shown], $this->service->findForRow(12, 'alice'));
		$this->assertSame(1, $this->service->countForRow(12, 'alice'));
	}

	public function testALinkOfARowToItselfIsListedOnce(): void {
		$this->grant(true, false);
		$self = $this->rowLink('12', '12');
		$this->linkMapper->method('findBySource')->willReturn([$self]);
		$this->linkMapper->method('findByTarget')->willReturn([$self]);
		$this->linkTargets->method('openUrl')->willReturn('https://cloud/row/12');

		$this->assertSame(1, $this->service->countForRow(12, 'alice'));
	}

	public function testAnObjectListsTheLinksFromRowsTheUserMayOpen(): void {
		$this->linkTargets->method('mayLink')->with('file', '40', 'alice')->willReturn(true);
		$readable = new Link();
		$readable->setEnds('tables_row', '31', 'file', '40');
		$hidden = new Link();
		$hidden->setEnds('tables_row', '32', 'file', '40');
		$fromTable = new Link();
		$fromTable->setEnds('tables_table', '3', 'file', '40');
		$this->linkMapper->expects($this->once())->method('findByTarget')->with('file', '40')->willReturn([$readable, $hidden, $fromTable]);
		$this->linkTargets->method('openUrl')
			->willReturnCallback(fn (string $type, string $id, string $userId) => $id === '31' ? 'https://cloud/row/31' : null);

		$links = $this->service->findToObject('file', '40', 'alice');

		$this->assertSame([$readable], $links);
		$this->assertSame(['incoming', 'https://cloud/row/31'], [$links[0]->getDirection(), $links[0]->getOpenUrl()]);
	}

	public function testAnObjectTheUserCannotOpenListsNothing(): void {
		$this->linkTargets->method('mayLink')->willReturn(false);
		$this->linkMapper->expects($this->never())->method('findByTarget');

		$this->expectException(NotFoundError::class);
		$this->service->findToObject('file', '40', 'alice');
	}

	public function testSomeoneWithoutReadAccessGetsNoCount(): void {
		$this->grant(false, false);
		$this->linkMapper->expects($this->never())->method('findBySource');

		$this->expectException(PermissionError::class);
		$this->service->countForRow(12, 'alice');
	}

	public function testSomeoneWithoutReadAccessListsNothing(): void {
		$this->grant(false, false);
		$this->linkMapper->expects($this->never())->method('findBySource');
		$this->linkMapper->expects($this->never())->method('findByTarget');

		$this->expectException(PermissionError::class);
		$this->service->findForRow(12, 'alice');
	}

	public function testAReaderWhoMayNotWriteCannotAddALink(): void {
		$this->grant(true, false);
		$this->linkMapper->expects($this->never())->method('insert');

		$this->expectException(PermissionError::class);
		$this->service->createForRow(12, 'mail-message', '<abc@example.org>', Link::TYPE_CORRESPONDENCE, null, 'alice');
	}

	public function testAnEditorAddsALinkWithBothEndsAndTheCreator(): void {
		$this->grant(true, true);
		$this->linkTargets->method('mayLink')->with('mail-message', '<abc@example.org>', 'alice')->willReturn(true);
		$this->linkTargets->method('summary')->willReturn([]);
		$this->linkMapper->expects($this->once())->method('insert')->willReturnArgument(0);

		$link = $this->service->createForRow(12, 'mail-message', '<abc@example.org>', Link::TYPE_CORRESPONDENCE, 'Offerte', 'alice');

		$this->assertSame('tables_row', $link->getSourceType());
		$this->assertSame('12', $link->getSourceId());
		$this->assertSame('<abc@example.org>', $link->getTargetId());
		$this->assertSame(Link::TYPE_CORRESPONDENCE, $link->getLinkType());
		$this->assertSame('Offerte', $link->getNote());
		$this->assertSame('alice', $link->getCreatedBy());
		$this->assertNull($link->getSummary(), 'a kind Tables does not know is stored without a summary');
		$this->assertSame('2026-12-18 10:00:00', $link->getCreatedAt());
	}

	public function testAnObjectTheEditorCannotOpenIsNotLinked(): void {
		$this->grant(true, true);
		$this->linkTargets->method('mayLink')->with('tables_row', '40', 'alice')->willReturn(false);
		$this->linkMapper->expects($this->never())->method('insert');

		$this->expectException(NotFoundError::class);
		$this->service->createForRow(12, 'tables_row', '40', Link::TYPE_RELATED, null, 'alice');
	}

	public function testAReaderWhoMayNotWriteIsRefusedBeforeTheTargetIsLookedUp(): void {
		$this->grant(true, false);
		$this->linkTargets->expects($this->never())->method('mayLink');

		$this->expectException(PermissionError::class);
		$this->service->createForRow(12, 'tables_row', '40', Link::TYPE_RELATED, null, 'alice');
	}

	public function testAPickedUrlIsLinkedAsTheObjectItOpens(): void {
		$this->grant(true, true);
		$this->linkTargets->method('fromUrl')->with('https://cloud/f/40')->willReturn(['file', '40']);
		$this->linkTargets->method('mayLink')->willReturn(true);
		$this->linkTargets->method('openUrl')->with('file', '40', 'alice')->willReturn('https://cloud/f/40');
		$this->linkTargets->method('summary')->with('file', '40', 'alice')->willReturn(['title' => 'permit.pdf']);
		$this->linkMapper->expects($this->once())->method('insert')->willReturnArgument(0);

		$link = $this->service->createForRowFromUrl(12, ' https://cloud/f/40 ', Link::TYPE_ATTACHMENT, null, 'alice');

		$this->assertSame(['file', '40', 'attachment'], [$link->getTargetType(), $link->getTargetId(), $link->getLinkType()]);
		$this->assertSame('https://cloud/f/40', $link->getOpenUrl(), 'the creator gets the URL of what they just linked');
		$this->assertSame(['title' => 'permit.pdf'], $link->getSummaryArray(), 'the title of the other end is kept on the link');
	}

	public function testAUrlThatNamesNoKnownObjectIsABadRequest(): void {
		$this->grant(true, true);
		$this->linkTargets->method('fromUrl')->willReturn(null);
		$this->linkMapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestError::class);
		$this->service->createForRowFromUrl(12, 'https://example.org/page', Link::TYPE_RELATED, null, 'alice');
	}

	public function testAnUnknownLinkTypeIsRefusedBeforeAnyLookup(): void {
		$this->rowMapper->expects($this->never())->method('getTableIdForRow');

		$this->expectException(BadRequestError::class);
		$this->service->createForRow(12, 'mail-message', 'x', 'owner', null, 'alice');
	}

	public function testALinkOnAMissingRowIsNotFound(): void {
		$this->grant(true, true);

		$this->expectException(NotFoundError::class);
		$this->service->findForRow(99, 'alice');
	}

	public function testAReaderWhoMayNotWriteCannotRemoveALink(): void {
		$this->grant(true, false);
		$link = new Link();
		$link->setEnds('tables_row', '12', 'deck-card', '7');
		$this->linkMapper->method('find')->with(5)->willReturn($link);
		$this->linkMapper->expects($this->never())->method('delete');

		$this->expectException(PermissionError::class);
		$this->service->delete(5, 'alice');
	}

	public function testAnEditorRemovesALinkAndAMissingOneIsNotFound(): void {
		$this->grant(true, true);
		$link = new Link();
		$link->setEnds('tables_row', '12', 'deck-card', '7');
		$this->linkMapper->method('find')->willReturnCallback(static function (int $id) use ($link): Link {
			if ($id === 5) {
				return $link;
			}
			throw new DoesNotExistException('none');
		});
		$this->linkMapper->expects($this->once())->method('delete')->with($link)->willReturn($link);

		$this->assertSame($link, $this->service->delete(5, 'alice'));
		$this->expectException(NotFoundError::class);
		$this->service->delete(6, 'alice');
	}

	public function testALinkOfAnotherRowIsNotFoundThroughThisRow(): void {
		$this->grant(true, true);
		$link = new Link();
		$link->setEnds('tables_row', '12', 'deck-card', '7');
		$this->linkMapper->method('find')->with(5)->willReturn($link);
		$this->linkMapper->expects($this->never())->method('delete');

		$this->expectException(NotFoundError::class);
		$this->service->delete(5, 'alice', 13);
	}

	public function testALinkOfTheNamedRowIsRemoved(): void {
		$this->grant(true, true);
		$link = new Link();
		$link->setEnds('tables_row', '12', 'deck-card', '7');
		$this->linkMapper->method('find')->with(5)->willReturn($link);
		$this->linkMapper->expects($this->once())->method('delete')->with($link)->willReturn($link);

		$this->assertSame($link, $this->service->delete(5, 'alice', 12));
	}

	public function testAnEditorChangesTheNoteAndAnEmptyNoteRemovesIt(): void {
		$this->grant(true, true);
		$link = new Link();
		$link->setEnds('tables_row', '12', 'deck-card', '7');
		$link->setNote('old');
		$this->linkMapper->method('find')->with(5)->willReturn($link);
		$this->linkMapper->expects($this->exactly(2))->method('update')->with($link)->willReturn($link);

		$this->assertSame('Bel terug', $this->service->changeNote(5, 'Bel terug', 'alice', 12)->getNote());
		$this->assertNull($this->service->changeNote(5, '', 'alice', 12)->getNote());
	}

	public function testAReaderWhoMayNotWriteCannotChangeANote(): void {
		$this->grant(true, false);
		$link = new Link();
		$link->setEnds('tables_row', '12', 'deck-card', '7');
		$this->linkMapper->method('find')->with(5)->willReturn($link);
		$this->linkMapper->expects($this->never())->method('update');

		$this->expectException(PermissionError::class);
		$this->service->changeNote(5, 'x', 'alice', 12);
	}

	public function testATooLongNoteOrAnotherRowsLinkIsRefusedWithoutAWrite(): void {
		$this->grant(true, true);
		$link = new Link();
		$link->setEnds('tables_row', '12', 'deck-card', '7');
		$this->linkMapper->method('find')->with(5)->willReturn($link);
		$this->linkMapper->expects($this->never())->method('update');

		try {
			$this->service->changeNote(5, str_repeat('a', LinkService::MAX_NOTE_LENGTH + 1), 'alice', 12);
			$this->fail('a note over the limit was accepted');
		} catch (BadRequestError) {
		}
		$this->expectException(NotFoundError::class);
		$this->service->changeNote(5, 'x', 'alice', 13);
	}
}
