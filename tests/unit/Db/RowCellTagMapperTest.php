<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\RowCellTagMapper;
use OCP\IDBConnection;
use OCP\IUserSession;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use PHPUnit\Framework\TestCase;

class RowCellTagMapperTest extends TestCase {
	public function testATagCellCarriesTheTagNameLoadedAgainOnlyForAnUnknownTag(): void {
		$tag = $this->createMock(ISystemTag::class);
		$tag->method('getId')->willReturn('7');
		$tag->method('getName')->willReturn('Urgent');
		$tagManager = $this->createMock(ISystemTagManager::class);
		$tagManager->expects($this->exactly(2))->method('getAllTags')->willReturn([7 => $tag]);
		$tagManager->method('canUserSeeTag')->willReturn(true);
		$mapper = new RowCellTagMapper($this->createMock(IDBConnection::class), $tagManager, $this->createMock(IUserSession::class));
		$column = new Column();

		$this->assertSame(['id' => 7, 'name' => 'Urgent'], $mapper->formatRowData($column, ['value' => '7']));
		$this->assertSame(['id' => 7, 'name' => 'Urgent'], $mapper->formatRowData($column, ['value' => 7]));
		$this->assertSame(['id' => 8, 'name' => '8'], $mapper->formatRowData($column, ['value' => 8]), 'a tag that is gone shows its id');
		$this->assertSame(['id' => 8, 'name' => '8'], $mapper->formatRowData($column, ['value' => 8]), 'and is looked for only once');
	}

	public function testATagTheUserCannotSeeIsNotRead(): void {
		$visible = $this->createMock(ISystemTag::class);
		$visible->method('getId')->willReturn('7');
		$visible->method('getName')->willReturn('Urgent');
		$hidden = $this->createMock(ISystemTag::class);
		$hidden->method('getId')->willReturn('8');
		$hidden->method('getName')->willReturn('Secret');
		$tagManager = $this->createMock(ISystemTagManager::class);
		$tagManager->method('getAllTags')->willReturn([7 => $visible, 8 => $hidden]);
		$tagManager->method('canUserSeeTag')->willReturnCallback(static fn (ISystemTag $tag, $user): bool => $user === null && $tag->getId() === '7');
		$mapper = new RowCellTagMapper($this->createMock(IDBConnection::class), $tagManager, $this->createMock(IUserSession::class));
		$column = new Column();

		$this->assertSame(['id' => 7, 'name' => 'Urgent'], $mapper->formatRowData($column, ['value' => 7]));
		$this->assertNull($mapper->formatRowData($column, ['value' => 8]), 'without a user, as on a public link, only tags everyone sees are read');
	}

	public function testOnAPublicLinkTagsAreReadAsForNoUserWhoeverIsLoggedIn(): void {
		$hidden = $this->createMock(ISystemTag::class);
		$hidden->method('getId')->willReturn('8');
		$hidden->method('getName')->willReturn('Secret');
		$tagManager = $this->createMock(ISystemTagManager::class);
		$tagManager->method('getAllTags')->willReturn([8 => $hidden]);
		$tagManager->method('canUserSeeTag')->willReturnCallback(static fn (ISystemTag $tag, $user): bool => $user !== null);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($this->createMock(\OCP\IUser::class));
		$mapper = new RowCellTagMapper($this->createMock(IDBConnection::class), $tagManager, $session);
		$mapper->setPublicContext();

		$this->assertNull($mapper->formatRowData(new Column(), ['value' => 8]));
		$this->assertSame([8], $mapper->hiddenTagIds());
	}
}
