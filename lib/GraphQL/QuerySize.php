<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\GraphQL;

use OCA\Tables\Vendor\GraphQL\Language\AST\DocumentNode;
use OCA\Tables\Vendor\GraphQL\Language\AST\FieldNode;
use OCA\Tables\Vendor\GraphQL\Language\AST\FragmentDefinitionNode;
use OCA\Tables\Vendor\GraphQL\Language\AST\FragmentSpreadNode;
use OCA\Tables\Vendor\GraphQL\Language\AST\InlineFragmentNode;
use OCA\Tables\Vendor\GraphQL\Language\AST\OperationDefinitionNode;
use OCA\Tables\Vendor\GraphQL\Language\AST\SelectionSetNode;

/**
 * The number of fields of the largest operation of a document, with each fragment counted
 * each time it is spread. A fragment is counted once and its count reused, so this takes
 * time in proportion to the document, also where expanding its fragments would not.
 */
final class QuerySize {
	/** @var array<string, FragmentDefinitionNode> */
	private array $fragments = [];
	/** @var array<string, int> */
	private array $fragmentSizes = [];
	/** @var array<string, true> */
	private array $counting = [];

	/**
	 * @param int $max the count stops just above it
	 * @return int at most $max + 1
	 */
	public static function fieldCount(DocumentNode $document, int $max): int {
		$size = new self($max);
		foreach ($document->definitions as $definition) {
			if ($definition instanceof FragmentDefinitionNode) {
				$size->fragments[$definition->name->value] = $definition;
			}
		}
		$largest = 0;
		foreach ($document->definitions as $definition) {
			if ($definition instanceof OperationDefinitionNode) {
				$largest = max($largest, $size->countSelections($definition->selectionSet));
			}
		}
		return $largest;
	}

	private function __construct(
		private readonly int $max,
	) {
	}

	private function countSelections(SelectionSetNode $selectionSet): int {
		$count = 0;
		foreach ($selectionSet->selections as $selection) {
			$count += match (true) {
				$selection instanceof FieldNode => 1 + ($selection->selectionSet === null ? 0 : $this->countSelections($selection->selectionSet)),
				$selection instanceof InlineFragmentNode => $this->countSelections($selection->selectionSet),
				$selection instanceof FragmentSpreadNode => $this->countFragment($selection->name->value),
				default => 0,
			};
			if ($count > $this->max) {
				return $this->max + 1;
			}
		}
		return $count;
	}

	/**
	 * An unknown fragment counts nothing, as validation refuses it. A fragment spread inside
	 * itself counts as above the maximum: it would expand without end, and counting it as
	 * less would let the fragments around it be expanded first.
	 */
	private function countFragment(string $name): int {
		if (isset($this->fragmentSizes[$name])) {
			return $this->fragmentSizes[$name];
		}
		if (isset($this->counting[$name])) {
			return $this->max + 1;
		}
		if (!isset($this->fragments[$name])) {
			return 0;
		}
		$this->counting[$name] = true;
		$size = $this->countSelections($this->fragments[$name]->selectionSet);
		unset($this->counting[$name]);
		return $this->fragmentSizes[$name] = $size;
	}
}
