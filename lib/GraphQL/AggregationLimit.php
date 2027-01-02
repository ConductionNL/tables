<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\GraphQL;

use OCA\Tables\Vendor\GraphQL\Error\Error;
use OCA\Tables\Vendor\GraphQL\Language\AST\FieldNode;
use OCA\Tables\Vendor\GraphQL\Language\AST\FragmentDefinitionNode;
use OCA\Tables\Vendor\GraphQL\Language\AST\FragmentSpreadNode;
use OCA\Tables\Vendor\GraphQL\Language\AST\InlineFragmentNode;
use OCA\Tables\Vendor\GraphQL\Language\AST\NodeKind;
use OCA\Tables\Vendor\GraphQL\Language\AST\OperationDefinitionNode;
use OCA\Tables\Vendor\GraphQL\Language\AST\SelectionSetNode;
use OCA\Tables\Vendor\GraphQL\Validator\QueryValidationContext;
use OCA\Tables\Vendor\GraphQL\Validator\Rules\ValidationRule;

/**
 * Refuses an operation that asks for more aggregations, the fields of a table that each
 * run a query (value, grouped, timeseries and distinct), or more aggregate fields below
 * them (count, sum, avg, min and max) than allowed. Fragments count each time they are
 * spread.
 */
class AggregationLimit extends ValidationRule {
	public function __construct(
		private readonly int $maxAggregations,
		private readonly int $maxAggregateFields,
	) {
	}

	public function getVisitor(QueryValidationContext $context): array {
		$fragments = [];
		foreach ($context->getDocument()->definitions as $definition) {
			if ($definition instanceof FragmentDefinitionNode) {
				$fragments[$definition->name->value] = $definition;
			}
		}

		return [
			NodeKind::OPERATION_DEFINITION => [
				'leave' => function (OperationDefinitionNode $operation) use ($context, $fragments): void {
					$counts = ['aggregations' => 0, 'fields' => 0];
					$this->countFields($operation->selectionSet, 0, $fragments, [], $counts);
					if ($counts['aggregations'] > $this->maxAggregations) {
						$context->reportError(new Error(sprintf('The query asks for %d aggregations, at most %d are allowed.', $counts['aggregations'], $this->maxAggregations)));
					}
					if ($counts['fields'] > $this->maxAggregateFields) {
						$context->reportError(new Error(sprintf('The query asks for %d aggregate fields, at most %d are allowed.', $counts['fields'], $this->maxAggregateFields)));
					}
				},
			],
		];
	}

	/**
	 * Counts the aggregations at depth 1, below a table or view, and the aggregate fields
	 * at depth 2, below an aggregation.
	 *
	 * @param array<string, FragmentDefinitionNode> $fragments
	 * @param array<string, true> $spreading the fragments being spread, so a cycle ends
	 * @param array{aggregations: int, fields: int} $counts
	 */
	private function countFields(SelectionSetNode $selectionSet, int $depth, array $fragments, array $spreading, array &$counts): void {
		foreach ($selectionSet->selections as $selection) {
			if ($selection instanceof InlineFragmentNode) {
				$this->countFields($selection->selectionSet, $depth, $fragments, $spreading, $counts);
				continue;
			}
			if ($selection instanceof FragmentSpreadNode) {
				$name = $selection->name->value;
				if (isset($fragments[$name]) && !isset($spreading[$name])) {
					$this->countFields($fragments[$name]->selectionSet, $depth, $fragments, $spreading + [$name => true], $counts);
				}
				continue;
			}
			if (!$selection instanceof FieldNode || str_starts_with($selection->name->value, '__')) {
				continue;
			}
			$fieldName = $selection->name->value;
			if ($depth === 1 && in_array($fieldName, SchemaBuilder::DATA_FIELDS, true)) {
				$counts['aggregations']++;
			}
			if ($depth === 2 && in_array($fieldName, SchemaBuilder::AGGREGATE_FIELDS, true)) {
				$counts['fields']++;
			}
			if ($depth < 2 && $selection->selectionSet !== null) {
				$this->countFields($selection->selectionSet, $depth + 1, $fragments, $spreading, $counts);
			}
		}
	}
}
