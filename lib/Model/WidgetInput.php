<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Model;

use OCA\Tables\Db\Widget;

/**
 * A widget as {@see \OCA\Tables\Service\GridWidgetTypes::readWidget()} read it: every
 * field checked against its type. `id` is the widget it changes, null for a new one. A
 * widget in a tab names its tabs widget by its position in the same list (`parentIndex`),
 * or by the id of a widget in the list (`parentId`) until
 * {@see \OCA\Tables\Service\GridWidgetTypes::resolveParents()} turns it into a position,
 * and the tab by its key (`parentTab`). `style` is the widget's theme colours, null for none;
 * `hasStyle` tells whether the input named a style at all. `groups` are the groups that see
 * the widget when `hasGroups` is true; without them a saved widget keeps its groups and a
 * new one is seen by everyone.
 *
 * @psalm-import-type TablesWidgetValue from \OCA\Tables\ResponseDefinitions
 */
final class WidgetInput {
	/**
	 * @param array<string, TablesWidgetValue> $settings
	 * @param list<string>|null $groups
	 */
	public function __construct(
		public readonly ?int $id,
		public readonly string $type,
		public readonly ?string $title,
		public readonly ?string $icon,
		public readonly ?string $description,
		public readonly int $gridX,
		public readonly int $gridY,
		public readonly int $gridWidth,
		public readonly int $gridHeight,
		public readonly array $settings,
		public readonly ?int $nodeRelId,
		public readonly ?int $parentIndex = null,
		public readonly ?string $parentTab = null,
		public readonly ?int $parentId = null,
		public readonly ?WidgetStyle $style = null,
		public readonly ?array $groups = null,
		public readonly bool $hasGroups = false,
		public readonly bool $hasStyle = true,
	) {
	}

	/**
	 * @param array<string, mixed> $changes constructor arguments by name
	 */
	private function with(array $changes): self {
		/** @psalm-suppress MixedArgument */
		return new self(...array_merge(get_object_vars($this), $changes));
	}

	public function withNodeRelId(?int $nodeRelId): self {
		return $this->with(['nodeRelId' => $nodeRelId]);
	}

	/**
	 * @param array<string, mixed> $settings
	 */
	public function withSettings(array $settings): self {
		return $this->with(['settings' => $settings]);
	}

	public function withId(?int $id): self {
		return $this->with(['id' => $id]);
	}

	/**
	 * The same widget in the tab `$parentTab` of the tabs widget at `$parentIndex`, or on the
	 * page when `$parentIndex` is null.
	 */
	public function withParent(?int $parentIndex, ?string $parentTab): self {
		return $this->with(['parentIndex' => $parentIndex, 'parentTab' => $parentTab, 'parentId' => null]);
	}

	/**
	 * @param list<string>|null $groups the groups that see the widget, null for everyone
	 */
	public function withGroups(?array $groups): self {
		return $this->with(['groups' => $groups, 'hasGroups' => true]);
	}

	public function withStyle(?WidgetStyle $style): self {
		return $this->with(['style' => $style, 'hasStyle' => true]);
	}
}
