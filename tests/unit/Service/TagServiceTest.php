<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Service\TagService;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\TagNotFoundException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class TagServiceTest extends TestCase {
	private ISystemTagManager&MockObject $tagManager;
	private TagService $service;
	/** @var array<int, ISystemTag> */
	private array $tags = [];
	/** @var list<int> tag ids alice may see and assign */
	private array $assignable = [];
	/** @var list<int> tag ids nobody but an administrator sees */
	private array $invisible = [];

	protected function setUp(): void {
		$this->tagManager = $this->createMock(ISystemTagManager::class);
		$this->tagManager->method('getAllTags')->willReturnCallback(fn (): array => $this->tags);
		$this->tagManager->method('canUserSeeTag')->willReturnCallback(fn (ISystemTag $tag): bool => !in_array((int)$tag->getId(), $this->invisible, true));
		$this->tagManager->method('canUserAssignTag')->willReturnCallback(fn (ISystemTag $tag): bool => in_array((int)$tag->getId(), $this->assignable, true));
		$this->tagManager->method('getTagsByIds')->willReturnCallback(function (array $ids): array {
			$missing = array_values(array_filter($ids, fn (string $id): bool => !isset($this->tags[(int)$id])));
			if ($missing !== []) {
				throw new TagNotFoundException('missing', 0, null, $missing);
			}
			return array_map(fn (string $id): ISystemTag => $this->tags[(int)$id], $ids);
		});
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->willReturn($this->createMock(IUser::class));
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));
		$this->service = new TagService($this->tagManager, $userManager, $l10n);

		$this->givenTag(7, 'urgent', true);
		$this->givenTag(8, 'Secret', false);
		$this->givenTag(9, 'Backlog', true);
	}

	public function testListsTheAssignableTagsByName(): void {
		$names = array_map(static fn (ISystemTag $tag): string => $tag->getName(), $this->service->findAssignable('alice'));

		$this->assertSame(['Backlog', 'urgent'], $names);
	}

	public function testRefusesATagTheUserMayNotAssign(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The tag Secret cannot be assigned.');

		$this->service->assertAssignable([7, 8], 'alice');
	}

	public function testRefusesAnIdThatIsNoTag(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('There is no tag with id 99.');

		$this->service->assertAssignable([7, 99], 'alice');
	}

	public function testMapsNamesIgnoringCase(): void {
		$this->assertSame([7, 9], $this->service->idsForNames(['URGENT', 'backlog', 'Urgent'], 'alice', false));
	}

	public function testANameTheUserCannotAssignOrCreateMapsToNothing(): void {
		$this->tagManager->method('canUserCreateTag')->willReturn(false);

		$this->assertNull($this->service->idsForNames(['urgent', 'Secret'], 'alice', true));
	}

	public function testCreatesAMissingTagWhenTheUserMay(): void {
		$this->tagManager->method('canUserCreateTag')->willReturn(true);
		$this->tagManager->expects($this->once())->method('createTag')->with('Ideas', true, true)->willReturnCallback(fn (): ISystemTag => $this->givenTag(10, 'Ideas', true));

		$this->assertSame(['urgent' => 7, 'ideas' => 10], $this->service->idsByName(['urgent', 'Ideas'], 'alice', true));
	}

	public function testCreatingReturnsAnExistingAssignableTagIgnoringCase(): void {
		$this->tagManager->expects($this->never())->method('createTag');

		$this->assertSame($this->tags[7], $this->service->create(' URGENT ', 'alice'));
	}

	public function testCreatingATagThatExistsButCannotBeAssignedIsRefused(): void {
		$this->tagManager->expects($this->never())->method('createTag');

		$this->expectException(PermissionError::class);

		$this->service->create('secret', 'alice');
	}

	public function testCreatingIsRefusedWhenTheUserMayNotCreateTags(): void {
		$this->tagManager->method('canUserCreateTag')->willReturn(false);

		$this->expectException(PermissionError::class);

		$this->service->create('Ideas', 'alice');
	}

	public function testCreatingFindsTheTagUnderTheNameCoreStores(): void {
		$long = $this->givenTag(10, str_repeat('a', 64), true);
		$this->tagManager->expects($this->never())->method('createTag');

		$this->assertSame($long, $this->service->create(str_repeat('a', 70), 'alice'));
	}

	public function testANameIsComparedAsCoreStoresIt(): void {
		$this->givenTag(11, str_repeat('b', 64), false);

		$this->assertFalse($this->service->canUseNames([str_repeat('b', 70)], 'alice'), 'the long name is the tag alice may not assign');
	}

	public function testCreatingNeedsAName(): void {
		$this->expectException(BadRequestError::class);

		$this->service->create('  ', 'alice');
	}

	public function testNamesLeaveOutTagsThatNoLongerExist(): void {
		$this->assertSame([7 => 'urgent', 9 => 'Backlog'], $this->service->namesForIds([7, 99, 9, 7], 'alice'));
	}

	public function testNamesLeaveOutTagsTheUserCannotSee(): void {
		$this->invisible = [9];

		$this->assertSame([7 => 'urgent'], $this->service->namesForIds([7, 9], 'alice'));
	}

	public function testHiddenIdsAreTheTagsTheUserCannotSee(): void {
		$this->invisible = [9];

		$this->assertSame([9], $this->service->hiddenIds([7, 9, 99], 'alice'));
	}

	public function testWithoutAUserATagNobodySeesIsNotFound(): void {
		$this->invisible = [8];

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('There is no tag with id 8.');

		$this->service->findByIds([7, 8], '');
	}

	public function testWithoutAUserNoTagCanBeAssignedAndNoneIsNamed(): void {
		try {
			$this->service->assertAssignable([8], '');
			$this->fail('A tag was assigned without a user.');
		} catch (BadRequestError $e) {
			$this->assertStringNotContainsString('Secret', $e->getMessage());
		}
		$this->service->assertAssignable([], '');
	}

	public function testNamesCanBeUsedWhenTheyAreAssignableOrMayBeCreated(): void {
		$this->tagManager->method('canUserCreateTag')->willReturnOnConsecutiveCalls(true, false);

		$this->assertTrue($this->service->canUseNames(['URGENT', 'backlog'], 'alice'), 'assignable tags, ignoring case');
		$this->assertFalse($this->service->canUseNames(['urgent', 'secret'], 'alice'), 'a tag that exists but cannot be assigned');
		$this->assertTrue($this->service->canUseNames(['Ideas'], 'alice'), 'a new tag the user may create');
		$this->assertFalse($this->service->canUseNames(['Ideas'], 'alice'), 'a new tag the user may not create');
	}

	private function givenTag(int $id, string $name, bool $assignable): ISystemTag {
		$tag = $this->createMock(ISystemTag::class);
		$tag->method('getId')->willReturn((string)$id);
		$tag->method('getName')->willReturn($name);
		$this->tags[$id] = $tag;
		if ($assignable) {
			$this->assignable[] = $id;
		}
		return $tag;
	}
}
