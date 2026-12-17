<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\PermissionError;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\TagAlreadyExistsException;
use OCP\SystemTag\TagCreationForbiddenException;
use OCP\SystemTag\TagNotFoundException;
use OCP\Util;

/**
 * The Nextcloud system tags as tag columns use them. Core decides who may see, assign and
 * create a tag; this service only applies those rules for the user at hand.
 */
class TagService {
	public function __construct(
		private readonly ISystemTagManager $tagManager,
		private readonly IUserManager $userManager,
		private readonly IL10N $l,
	) {
	}

	/**
	 * The tags the user may assign, ordered by name.
	 *
	 * @return list<ISystemTag>
	 */
	public function findAssignable(?string $userId): array {
		$user = $this->user($userId);
		$tags = array_values(array_filter(
			$this->tagManager->getAllTags(),
			fn (ISystemTag $tag): bool => $this->isAssignable($tag, $user),
		));
		usort($tags, static fn (ISystemTag $a, ISystemTag $b): int => strcasecmp($a->getName(), $b->getName()));
		return $tags;
	}

	public function canCreate(?string $userId): bool {
		return $this->tagManager->canUserCreateTag($this->user($userId));
	}

	/**
	 * Creates a tag that everyone can see and assign, or returns the existing tag of that name
	 * when the user may assign it.
	 *
	 * @throws BadRequestError when the name is empty
	 * @throws PermissionError when the user may not create tags, or not assign the existing one
	 */
	public function create(string $name, ?string $userId): ISystemTag {
		$name = self::storedName($name);
		if ($name === '') {
			throw $this->badRequest($this->l->t('A tag needs a name.'));
		}
		$user = $this->user($userId);
		$existing = $this->findByName($name, $user);
		if ($existing !== null) {
			return $this->assignableOrRefused($existing, $user, $userId);
		}
		if (!$this->tagManager->canUserCreateTag($user)) {
			throw new PermissionError('User ' . $userId . ' may not create tags');
		}
		try {
			return $this->tagManager->createTag($name, true, true, $user);
		} catch (TagAlreadyExistsException) {
			// created in the meantime, or under a different case than any tag found above
			$existing = $this->findByName($name, $user);
			if ($existing === null) {
				throw new PermissionError('The tag ' . $name . ' exists but cannot be seen by ' . $userId);
			}
			return $this->assignableOrRefused($existing, $user, $userId);
		} catch (TagCreationForbiddenException $e) {
			throw new PermissionError('User ' . $userId . ' may not create tags', 0, $e);
		}
	}

	/**
	 * The tag of this name, compared ignoring case as core's unique index does, preferring one
	 * the user may assign.
	 */
	private function findByName(string $name, ?IUser $user): ?ISystemTag {
		$found = null;
		foreach ($this->tagManager->getAllTags() as $tag) {
			if (mb_strtolower($tag->getName()) !== mb_strtolower($name)) {
				continue;
			}
			if ($this->isAssignable($tag, $user)) {
				return $tag;
			}
			$found ??= $tag;
		}
		return $found;
	}

	/**
	 * @throws PermissionError
	 */
	private function assignableOrRefused(ISystemTag $tag, ?IUser $user, ?string $userId): ISystemTag {
		if (!$this->isAssignable($tag, $user)) {
			throw new PermissionError('The tag ' . $tag->getName() . ' exists but cannot be assigned by ' . $userId);
		}
		return $tag;
	}

	/**
	 * The tags with these ids, by id. A tag the user cannot see is not found, also without a
	 * user, as on a public link, where only tags everyone sees are found.
	 *
	 * @param list<int> $tagIds
	 * @return array<int, ISystemTag>
	 * @throws BadRequestError naming the first id that is not a tag the user can see
	 */
	public function findByIds(array $tagIds, ?string $userId): array {
		if ($tagIds === []) {
			return [];
		}
		$user = $this->user($userId);
		try {
			$tags = $this->tagManager->getTagsByIds(array_map(strval(...), $tagIds), $user);
		} catch (TagNotFoundException $e) {
			$missing = $e->getMissingTags()[0] ?? implode(', ', $tagIds);
			throw $this->badRequest($this->l->t('There is no tag with id %1$s.', [$missing]));
		} catch (\InvalidArgumentException) {
			throw $this->badRequest($this->l->t('Tag ids must be numbers.'));
		}
		$byId = [];
		foreach ($tags as $tag) {
			// core only hides tags when it is given a user
			if ($user === null && !$this->tagManager->canUserSeeTag($tag, null)) {
				throw $this->badRequest($this->l->t('There is no tag with id %1$s.', [$tag->getId()]));
			}
			$byId[(int)$tag->getId()] = $tag;
		}
		return $byId;
	}

	/**
	 * Those of these tag ids that are tags the user cannot see. Tags that no longer exist are not
	 * among them.
	 *
	 * @param list<int> $tagIds
	 * @return list<int>
	 */
	public function hiddenIds(array $tagIds, ?string $userId): array {
		$user = $this->user($userId);
		$hidden = [];
		foreach ($this->existingTags($tagIds) as $tag) {
			if (!$this->tagManager->canUserSeeTag($tag, $user)) {
				$hidden[] = (int)$tag->getId();
			}
		}
		return $hidden;
	}

	/**
	 * Throws unless the user may assign every tag; tags they could see but not assign name the
	 * first one in the message. Without a user, as on a public link, no tag can be assigned.
	 *
	 * @param list<int> $tagIds
	 * @throws BadRequestError
	 */
	public function assertAssignable(array $tagIds, ?string $userId): void {
		if ($tagIds === []) {
			return;
		}
		$user = $this->user($userId);
		if ($user === null) {
			throw $this->badRequest($this->l->t('Tags can only be changed by a logged in user.'));
		}
		foreach ($this->findByIds($tagIds, $userId) as $tag) {
			if (!$this->isAssignable($tag, $user)) {
				throw $this->badRequest($this->l->t('The tag %1$s cannot be assigned.', [$tag->getName()]));
			}
		}
	}

	/**
	 * The ids of the tags with these names, as imports give them. Missing tags are created when
	 * the user may create tags.
	 *
	 * @param list<string> $names
	 * @return list<int>|null null when a name is neither an assignable tag nor may be created
	 */
	public function idsForNames(array $names, ?string $userId, bool $createMissing): ?array {
		$names = array_values(array_filter(array_map(trim(...), $names), static fn (string $name): bool => $name !== ''));
		$byName = $this->idsByName($names, $userId, $createMissing);
		$ids = [];
		foreach ($names as $name) {
			$id = $byName[mb_strtolower($name)] ?? null;
			if ($id === null) {
				return null;
			}
			$ids[] = $id;
		}
		return array_values(array_unique($ids));
	}

	/**
	 * The ids of those of these names that are assignable tags, or could be created, by lower-cased
	 * name. Names are compared ignoring case, as core does.
	 *
	 * @param list<string> $names
	 * @return array<string, int>
	 */
	public function idsByName(array $names, ?string $userId, bool $createMissing): array {
		$user = $this->user($userId);
		$assignable = [];
		foreach ($this->tagManager->getAllTags() as $tag) {
			if ($this->isAssignable($tag, $user)) {
				$assignable[mb_strtolower($tag->getName())] = (int)$tag->getId();
			}
		}
		$canCreate = $createMissing && $this->tagManager->canUserCreateTag($user);
		$byName = [];
		foreach ($names as $name) {
			$key = mb_strtolower(trim($name));
			if ($key === '' || isset($byName[$key])) {
				continue;
			}
			$storedKey = mb_strtolower(self::storedName($name));
			if (isset($assignable[$storedKey])) {
				$byName[$key] = $assignable[$storedKey];
				continue;
			}
			if (!$canCreate) {
				continue;
			}
			try {
				$byName[$key] = (int)$this->create(trim($name), $userId)->getId();
			} catch (BadRequestError|PermissionError) {
			}
		}
		return $byName;
	}

	/**
	 * The names of the tags with these ids, for exports. Tags that no longer exist, or that the
	 * user cannot see, are left out.
	 *
	 * @param list<int> $tagIds
	 * @return array<int, string> by id
	 */
	public function namesForIds(array $tagIds, ?string $userId): array {
		$user = $this->user($userId);
		$names = [];
		foreach ($this->existingTags($tagIds) as $tag) {
			if ($this->tagManager->canUserSeeTag($tag, $user)) {
				$names[(int)$tag->getId()] = $tag->getName();
			}
		}
		return $names;
	}

	/**
	 * Whether every name is a tag the user may assign, or a tag that does not exist yet and that
	 * the user may create.
	 *
	 * @param list<string> $names
	 */
	public function canUseNames(array $names, ?string $userId): bool {
		$user = $this->user($userId);
		$assignable = [];
		$existing = [];
		foreach ($this->tagManager->getAllTags() as $tag) {
			$key = mb_strtolower($tag->getName());
			$existing[$key] = true;
			if ($this->isAssignable($tag, $user)) {
				$assignable[$key] = true;
			}
		}
		$canCreate = null;
		foreach ($names as $name) {
			$key = mb_strtolower(self::storedName($name));
			if ($key === '' || isset($assignable[$key])) {
				continue;
			}
			if (isset($existing[$key])) {
				return false;
			}
			$canCreate ??= $this->tagManager->canUserCreateTag($user);
			if (!$canCreate) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The tags with these ids that exist, whoever can see them.
	 *
	 * @param list<int> $tagIds
	 * @return list<ISystemTag>
	 */
	private function existingTags(array $tagIds): array {
		$wanted = array_map(strval(...), array_values(array_unique($tagIds)));
		if ($wanted === []) {
			return [];
		}
		try {
			$tags = $this->tagManager->getTagsByIds($wanted);
		} catch (TagNotFoundException $e) {
			$found = array_values(array_diff($wanted, $e->getMissingTags()));
			$tags = $found === [] ? [] : $this->tagManager->getTagsByIds($found);
		}
		return array_values($tags);
	}

	/**
	 * The name as core stores a new tag, so the tag it already has under that name is found:
	 * core drops characters that are no letters, spaces or symbols (from Nextcloud 34.0.2 on)
	 * and keeps the first 64 bytes.
	 */
	private static function storedName(string $name): string {
		$name = trim($name);
		if (method_exists(Util::class, 'sanitizeWordsAndEmojis')) {
			$name = (string)call_user_func([Util::class, 'sanitizeWordsAndEmojis'], $name);
		}
		return substr($name, 0, 64);
	}

	private function isAssignable(ISystemTag $tag, ?IUser $user): bool {
		return $this->tagManager->canUserSeeTag($tag, $user) && $this->tagManager->canUserAssignTag($tag, $user);
	}

	private function user(?string $userId): ?IUser {
		return $userId === null || $userId === '' ? null : $this->userManager->get($userId);
	}

	private function badRequest(string $translatedMessage): BadRequestError {
		return new BadRequestError($translatedMessage, 0, null, $translatedMessage);
	}
}
