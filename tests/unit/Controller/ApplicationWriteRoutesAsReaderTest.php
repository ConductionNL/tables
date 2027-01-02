<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OC\AppFramework\Utility\ControllerMethodReflector;
use OCA\Tables\Db\Application;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Middleware\PermissionMiddleware;
use OCA\Tables\Service\ApplicationService;
use OCA\Tables\Service\PermissionsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Every write route of an application, in its api/2/applications form and in its deprecated
 * api/2/contexts form, is refused with 403 for a reader of the application before the
 * controller runs.
 */
class ApplicationWriteRoutesAsReaderTest extends TestCase {
	/**
	 * Writes a reader may make: they change only the reader's own filter or preferences.
	 */
	private const OWN_WRITES = [
		'PUT /api/2/applications/{contextId}/pages/{pageId}/filter',
		'PUT /api/2/applications/{contextId}/preferences',
	];

	/**
	 * @return array<string, array{string, class-string, string}>
	 */
	public static function writeRoutes(): array {
		$routes = [];
		foreach (ApplicationRouteAliasesTest::applicationRoutes() as $route) {
			$key = $route['verb'] . ' ' . $route['url'];
			if ($route['verb'] === 'GET' || !str_contains($route['url'], '{contextId}') || in_array($key, self::OWN_WRITES, true)) {
				continue;
			}
			$routes[$key] = [$route['url'], $route['controller'], $route['method']];
		}
		return $routes;
	}

	public function testBothFormsOfTheRoutesAreCovered(): void {
		$urls = array_column(self::writeRoutes(), 0);
		$this->assertNotEmpty(array_filter($urls, static fn (string $url): bool => str_starts_with($url, '/api/2/applications/')));
		$this->assertNotEmpty(array_filter($urls, static fn (string $url): bool => str_starts_with($url, '/api/2/contexts/')));
	}

	/**
	 * @param class-string $controllerClass
	 */
	#[DataProvider('writeRoutes')]
	public function testAReaderIsRefusedWith403(string $url, string $controllerClass, string $method): void {
		$params = ['contextId' => '7', 'pageId' => '2', 'itemId' => '3', 'widgetId' => '4', 'shareId' => '5'];
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $key, mixed $default = null): mixed => $params[$key] ?? $default);
		$permissions = $this->createMock(PermissionsService::class);
		$permissions->method('canAccessContextById')->willReturn(true);
		$permissions->method('canManageContextById')->willReturn(false);
		$permissions->method('canManageContext')->willReturn(false);
		$application = new Application();
		$application->setOwnerId('owner');
		$applicationService = $this->createMock(ApplicationService::class);
		$applicationService->method('findById')->willReturn($application);
		$reflector = new ControllerMethodReflector($this->createMock(LoggerInterface::class));
		$middleware = new PermissionMiddleware($reflector, $permissions, $request, 'reader', $applicationService, $this->createMock(ColumnMapper::class));
		/** @var Controller $controller */
		$controller = (new \ReflectionClass($controllerClass))->newInstanceWithoutConstructor();
		$reflector->reflect($controller, $method);

		try {
			$middleware->beforeController($controller, $method);
			$this->fail($url . ' lets a reader through to ' . $controllerClass . '::' . $method);
		} catch (\Exception $e) {
			try {
				$status = $middleware->afterException($controller, $method, $e)->getStatus();
			} catch (OCSForbiddenException) {
				$status = 403;
			}
			$this->assertSame(403, $status, $url . ': ' . $e->getMessage());
		}
	}
}
