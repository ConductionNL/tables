<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Model;

use OCA\Tables\Db\Page;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Helper\IconHelper;
use OCA\Tables\Helper\TextHelper;
use OCA\Tables\Validation\TechnicalNameValidator;

/**
 * The config of a links page: groups of cards, each card opening a page of the
 * application by its slug. Whether the slugs name pages of the application is for the
 * caller to check.
 *
 * @psalm-type LinksCard = array{label: string, description: ?string, icon: ?string, page: string}
 * @psalm-type LinksGroup = array{caption: ?string, cards: list<LinksCard>}
 */
final class LinksPageConfig implements PageConfig {
	public const MAX_GROUPS = 20;
	public const MAX_CARDS = 50;
	private const SHAPE = 'The config of a links page are {groups: [{caption, cards: [{label, description, icon, page}]}]}, with page the slug of a page of this application.';

	/**
	 * @param list<LinksGroup> $groups
	 */
	private function __construct(
		public readonly array $groups,
	) {
	}

	/**
	 * @throws BadRequestError
	 */
	public static function fromInputArray(mixed $config): self {
		if (!is_array($config) || !is_array($config['groups'] ?? null) || !array_is_list($config['groups'])) {
			throw new BadRequestError(self::SHAPE);
		}
		if (count($config['groups']) > self::MAX_GROUPS) {
			throw new BadRequestError('A links page has at most ' . self::MAX_GROUPS . ' groups.');
		}
		$groups = [];
		foreach ($config['groups'] as $index => $group) {
			$groups[] = self::group($group, $index + 1);
		}
		return new self($groups);
	}

	/**
	 * Config read back from a stored page, or null when it does not have the shape of
	 * links page config.
	 *
	 * @param array<string, mixed>|null $stored
	 */
	public static function fromStored(?array $stored): ?self {
		try {
			return self::fromInputArray($stored ?? ['groups' => []]);
		} catch (BadRequestError) {
			return null;
		}
	}

	public function pageType(): string {
		return Page::TYPE_LINKS;
	}

	/**
	 * The slugs the cards open, each once.
	 *
	 * @return list<string>
	 */
	public function pageSlugs(): array {
		$slugs = [];
		foreach ($this->groups as $group) {
			foreach ($group['cards'] as $card) {
				$slugs[$card['page']] = true;
			}
		}
		return array_keys($slugs);
	}

	/**
	 * This config without the cards that open `$slug`; groups keep their place, also
	 * when they are left without cards.
	 */
	public function withoutPage(string $slug): self {
		$groups = [];
		foreach ($this->groups as $group) {
			$group['cards'] = array_values(array_filter($group['cards'], static fn (array $card): bool => $card['page'] !== $slug));
			$groups[] = $group;
		}
		return new self($groups);
	}

	/**
	 * This config with each card opening the slug its page got: `$slugs` maps a slug
	 * the cards were written against to the slug of that page now. A card whose slug is
	 * not in the map opens no page any more and is dropped; groups keep their place.
	 *
	 * @param array<string, string> $slugs
	 */
	public function repointed(array $slugs): self {
		$groups = [];
		foreach ($this->groups as $group) {
			$cards = [];
			foreach ($group['cards'] as $card) {
				if (isset($slugs[$card['page']])) {
					$card['page'] = $slugs[$card['page']];
					$cards[] = $card;
				}
			}
			$group['cards'] = $cards;
			$groups[] = $group;
		}
		return new self($groups);
	}

	/**
	 * @return array{groups: list<LinksGroup>}
	 */
	public function toArray(): array {
		return ['groups' => $this->groups];
	}

	/**
	 * @return LinksGroup
	 * @throws BadRequestError
	 */
	private static function group(mixed $group, int $number): array {
		if (!is_array($group) || !is_array($group['cards'] ?? null) || !array_is_list($group['cards'])) {
			throw new BadRequestError(self::SHAPE);
		}
		if (count($group['cards']) > self::MAX_CARDS) {
			throw new BadRequestError('A group of a links page has at most ' . self::MAX_CARDS . ' cards.');
		}
		$cards = [];
		foreach ($group['cards'] as $index => $card) {
			$cards[] = self::card($card, 'card ' . ($index + 1) . ' of group ' . $number);
		}
		return ['caption' => TextHelper::title($group['caption'] ?? null, 'group ' . $number), 'cards' => $cards];
	}

	/**
	 * @return LinksCard
	 * @throws BadRequestError
	 */
	private static function card(mixed $card, string $of): array {
		if (!is_array($card)) {
			throw new BadRequestError(self::SHAPE);
		}
		$label = TextHelper::title($card['label'] ?? null, $of);
		if ($label === null) {
			throw new BadRequestError('The label of ' . $of . ' needs 1 to ' . TextHelper::TITLE_MAX_LENGTH . ' characters.');
		}
		$page = $card['page'] ?? null;
		if (!is_string($page) || !TechnicalNameValidator::isValid($page)) {
			throw new BadRequestError('The page of ' . $of . ' must be the slug of a page of this application.');
		}
		return [
			'label' => $label,
			'description' => TextHelper::description($card['description'] ?? null, $of),
			'icon' => IconHelper::optional($card['icon'] ?? null, $of),
			'page' => $page,
		];
	}
}
