<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Service\GraphQLService;
use OCA\Tables\Validation\TechnicalNameValidator;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class GraphQLController extends AOCSController {
	private const RATE_LIMIT = 60;
	private const RATE_LIMIT_PERIOD = 60;

	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		IL10N $n,
		string $userId,
		private readonly GraphQLService $graphQLService,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] Read aggregates and distinct values of the tables and views of an application with GraphQL
	 *
	 * The schema has a field per table or view of the application that the user can read, named after its slug, with the aggregations value, grouped, timeseries and distinct; introspection shows it. The response is a plain GraphQL response with data and errors, not wrapped in the OCS envelope. A query with more than 2000 fields (a fragment counting each time it is spread), more than 15 levels, a complexity above 1000, more than 10 aggregations or more than 50 aggregate fields is refused with an error.
	 *
	 * @param string $application The slug of the application
	 * @param string $query The GraphQL query
	 * @param array<string, mixed>|string|null $variables The values of the variables of the query, as an object or as a JSON string
	 * @param string|null $operationName The operation to run when the query holds several
	 * @return JSONResponse<Http::STATUS_OK, array<string, mixed>, array{}>|JSONResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{errors: list<array{message: string}>}, array{}>
	 *
	 * 200: The GraphQL response; a query that is refused or fails has errors with a message and a path
	 * 400: No query, variables that are no object or no valid JSON, or the slug matches applications of several owners
	 * 404: No application with the slug that the user can access
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: self::RATE_LIMIT, period: self::RATE_LIMIT_PERIOD)]
	#[ApiRoute(verb: 'POST', url: '/api/2/apps/{application}/graphql', requirements: ['application' => TechnicalNameValidator::ROUTE_PATTERN])]
	public function query(string $application, string $query = '', mixed $variables = null, ?string $operationName = null): JSONResponse {
		if (is_string($variables)) {
			try {
				$variables = $variables === '' ? null : json_decode($variables, true, 512, JSON_THROW_ON_ERROR);
			} catch (\JsonException) {
				return $this->requestError('The variables are no valid JSON.', Http::STATUS_BAD_REQUEST);
			}
		}
		if (trim($query) === '') {
			return $this->requestError('A query is needed.', Http::STATUS_BAD_REQUEST);
		}
		if ($variables !== null && (!is_array($variables) || ($variables !== [] && array_is_list($variables)))) {
			return $this->requestError('The variables are an object with a property per variable.', Http::STATUS_BAD_REQUEST);
		}

		try {
			return new JSONResponse($this->graphQLService->execute($application, $query, $variables, $operationName, $this->userId));
		} catch (BadRequestError $e) {
			return $this->requestError($e->getMessage(), Http::STATUS_BAD_REQUEST);
		} catch (NotFoundError $e) {
			$this->logger->info('A not found error occurred: ' . $e->getMessage(), ['exception' => $e]);
			return $this->requestError($this->n->t('No application with this slug was found.'), Http::STATUS_NOT_FOUND);
		} catch (InternalError|\Exception $e) {
			$this->logger->error('An internal error or exception occurred: ' . $e->getMessage(), ['exception' => $e]);
			return $this->requestError($this->n->t('An unexpected error occurred. More details can be found in the logs. Please reach out to your administration.'), Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * @template S of Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR
	 * @param S $status
	 * @return JSONResponse<S, array{errors: list<array{message: string}>}, array{}>
	 */
	private function requestError(string $message, int $status): JSONResponse {
		return new JSONResponse(['errors' => [['message' => $message]]], $status);
	}
}
