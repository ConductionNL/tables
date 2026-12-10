<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\GraphQLController;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Service\GraphQLService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class GraphQLControllerTest extends TestCase {
	private GraphQLService&MockObject $graphQLService;
	private GraphQLController $controller;

	protected function setUp(): void {
		$this->graphQLService = $this->createMock(GraphQLService::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->controller = new GraphQLController($this->createMock(IRequest::class), $this->createMock(LoggerInterface::class), $l10n, 'user1', $this->graphQLService);
	}

	public function testTheGraphQLResponseIsReturnedWithoutTheOcsEnvelope(): void {
		$this->graphQLService->expects($this->once())
			->method('execute')
			->with('sales', '{ orders { value { count } } }', ['a' => 1], 'Widget', 'user1')
			->willReturn(['data' => ['orders' => ['value' => ['count' => 3]]]]);

		$response = $this->controller->query('sales', '{ orders { value { count } } }', ['a' => 1], 'Widget');

		$this->assertInstanceOf(JSONResponse::class, $response);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['data' => ['orders' => ['value' => ['count' => 3]]]], $response->getData());
	}

	public function testVariablesCanBeAJsonString(): void {
		$this->graphQLService->expects($this->once())->method('execute')->with('sales', '{ a }', ['b' => 'c'], null, 'user1')->willReturn([]);

		$this->controller->query('sales', '{ a }', '{"b": "c"}');
	}

	/**
	 * @return array<string, array{string, mixed}>
	 */
	public static function invalidRequests(): array {
		return [
			'no query' => ['  ', null],
			'variables that are a list' => ['{ a }', [1, 2]],
			'variables that are no JSON object' => ['{ a }', '"text"'],
			'variables that are no valid JSON' => ['{ a }', '{"open": '],
		];
	}

	/**
	 * @dataProvider invalidRequests
	 */
	public function testAnInvalidRequestIsABadRequest(string $query, mixed $variables): void {
		$this->graphQLService->expects($this->never())->method('execute');

		$response = $this->controller->query('sales', $query, $variables);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertArrayHasKey('message', $response->getData()['errors'][0]);
	}

	/**
	 * @return array<string, array{\Exception, int}>
	 */
	public static function failures(): array {
		return [
			'an application the user cannot access' => [new NotFoundError('No application with the slug sales found.'), Http::STATUS_NOT_FOUND],
			'a slug of several owners' => [new BadRequestError('The slug sales matches more than one application you can access.'), Http::STATUS_BAD_REQUEST],
			'an internal error' => [new InternalError('database'), Http::STATUS_INTERNAL_SERVER_ERROR],
		];
	}

	/**
	 * @dataProvider failures
	 */
	public function testAFailureBeforeTheQueryRunsHasAStatus(\Exception $failure, int $status): void {
		$this->graphQLService->method('execute')->willThrowException($failure);

		$response = $this->controller->query('sales', '{ a }');

		$this->assertSame($status, $response->getStatus());
		$this->assertCount(1, $response->getData()['errors']);
		$this->assertStringNotContainsString('database', $response->getData()['errors'][0]['message']);
	}
}
