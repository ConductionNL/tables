<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\GraphQL\AggregateNode;
use OCA\Tables\GraphQL\AggregationLimit;
use OCA\Tables\GraphQL\QuerySize;
use OCA\Tables\GraphQL\SchemaBuilder;
use OCA\Tables\Vendor\GraphQL\Error\Error;
use OCA\Tables\Vendor\GraphQL\Error\SyntaxError;
use OCA\Tables\Vendor\GraphQL\GraphQL;
use OCA\Tables\Vendor\GraphQL\Language\AST\DocumentNode;
use OCA\Tables\Vendor\GraphQL\Language\Parser;
use OCA\Tables\Vendor\GraphQL\Type\Schema;
use OCA\Tables\Vendor\GraphQL\Validator\DocumentValidator;
use OCA\Tables\Vendor\GraphQL\Validator\Rules\QueryComplexity;
use OCA\Tables\Vendor\GraphQL\Validator\Rules\QueryDepth;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;
use Psr\Log\LoggerInterface;

/**
 * Runs GraphQL queries against the schema of an application: the tables and views in it
 * that the user can read. Queries above the limits are refused before they run.
 */
class GraphQLService {
	// the introspection query of GraphQL clients is about 11 levels deep
	public const MAX_QUERY_DEPTH = 15;
	public const MAX_QUERY_COMPLEXITY = 1000;
	public const MAX_AGGREGATIONS = 10;
	public const MAX_AGGREGATE_FIELDS = 50;
	// the introspection query of GraphQL clients has about 200 fields
	public const MAX_QUERY_FIELDS = 2000;

	public function __construct(
		private readonly ContextService $contextService,
		private readonly PermissionsService $permissionsService,
		private readonly FederationService $federationService,
		private readonly TableMapper $tableMapper,
		private readonly ViewMapper $viewMapper,
		private readonly ColumnMapper $columnMapper,
		private readonly SchemaBuilder $schemaBuilder,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @param array<string, mixed>|null $variables
	 * @return array<string, mixed> the GraphQL response, with data and errors
	 * @throws BadRequestError when the slug matches applications of several owners
	 * @throws NotFoundError when the user cannot access an application with the slug
	 * @throws InternalError
	 */
	public function execute(string $applicationSlug, string $query, ?array $variables, ?string $operationName, string $userId): array {
		// the size is checked first: the other limits expand every fragment each time it is spread
		$document = $this->parse($query);
		if ($document instanceof DocumentNode && QuerySize::fieldCount($document, self::MAX_QUERY_FIELDS) > self::MAX_QUERY_FIELDS) {
			return ['errors' => [['message' => sprintf('The query asks for more than %d fields, counting a fragment each time it is spread.', self::MAX_QUERY_FIELDS)]]];
		}
		$schema = $this->buildSchema($applicationSlug, $userId);

		$rules = DocumentValidator::allRules();
		$rules[QueryDepth::class] = new QueryDepth(self::MAX_QUERY_DEPTH);
		$rules[QueryComplexity::class] = new QueryComplexity(self::MAX_QUERY_COMPLEXITY);
		$rules[AggregationLimit::class] = new AggregationLimit(self::MAX_AGGREGATIONS, self::MAX_AGGREGATE_FIELDS);

		$result = GraphQL::executeQuery($schema, $document, null, null, $variables, $operationName, null, array_values($rules));
		$result->setErrorsHandler(function (array $errors, callable $formatter): array {
			foreach ($errors as $error) {
				if ($error instanceof Error && !$error->isClientSafe()) {
					$this->logger->error('A GraphQL query failed: ' . $error->getMessage(), ['exception' => $error->getPrevious() ?? $error]);
				}
			}
			return array_map($formatter, $errors);
		});
		return $result->toArray();
	}

	/**
	 * The parsed query, or the query itself when it has a syntax error, which the execution
	 * then reports.
	 */
	private function parse(string $query): DocumentNode|string {
		try {
			return Parser::parse($query);
		} catch (SyntaxError) {
			return $query;
		}
	}

	/**
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws InternalError
	 */
	public function buildSchema(string $applicationSlug, string $userId): Schema {
		try {
			$application = $this->contextService->findBySlug($applicationSlug, $userId);
			$nodes = [];
			foreach ($application->getNodes() ?? [] as $node) {
				$aggregateNode = $this->readableNode((int)$node['node_type'], (int)$node['node_id'], $node['slug'] ?? null, $userId);
				if ($aggregateNode !== null) {
					$nodes[] = $aggregateNode;
				}
			}
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
		return $this->schemaBuilder->build($application->getName(), $application->getSlug(), $nodes, $userId);
	}

	/**
	 * The table or view with the columns the user sees, null when the user cannot read its
	 * rows, when it is gone or when it is federated.
	 *
	 * @throws Exception
	 */
	private function readableNode(int $nodeType, int $nodeId, ?string $slug, string $userId): ?AggregateNode {
		if ($nodeType !== Application::NODE_TYPE_TABLE && $nodeType !== Application::NODE_TYPE_VIEW) {
			return null;
		}
		$nodeTypeName = $nodeType === Application::NODE_TYPE_TABLE ? 'table' : 'view';
		if (!$this->permissionsService->canReadRowsByElementId($nodeId, $nodeTypeName, $userId)
			|| $this->federationService->isNodeFederated($nodeId, $nodeTypeName)) {
			return null;
		}
		try {
			if ($nodeType === Application::NODE_TYPE_TABLE) {
				$title = $this->tableMapper->find($nodeId)->getTitle();
				$columns = $this->columnMapper->findAllByTable($nodeId);
			} else {
				$view = $this->viewMapper->find($nodeId);
				$title = $view->getTitle();
				$columns = $this->columnMapper->findAll($view->getColumnIds());
			}
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			return null;
		}
		return new AggregateNode($nodeType, $nodeId, $slug, (string)$title, $columns);
	}
}
