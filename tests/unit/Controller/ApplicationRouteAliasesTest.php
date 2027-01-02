<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use PHPUnit\Framework\TestCase;

/**
 * The api/2/applications routes are the routes of an application. The api/2/contexts routes
 * that existed before the rename stay as deprecated twins that reach the same controller
 * method; no new route is added under api/2/contexts.
 */
class ApplicationRouteAliasesTest extends TestCase {
	private const OLD = '/api/2/contexts';
	private const NEW = '/api/2/applications';

	/**
	 * The api/2/contexts operations that existed before the rename, the only ones kept as twins.
	 */
	private const LEGACY = [
		'DELETE /api/2/contexts/{contextId}',
		'DELETE /api/2/contexts/{contextId}/menu/{itemId}',
		'DELETE /api/2/contexts/{contextId}/pages/{pageId}',
		'DELETE /api/2/contexts/{contextSlug}/{nodeSlug}/{rowId}',
		'GET /api/2/contexts',
		'GET /api/2/contexts/{contextId}',
		'GET /api/2/contexts/{contextId}/menu',
		'GET /api/2/contexts/{contextId}/pages/{pageId}',
		'GET /api/2/contexts/{contextId}/pages/{slug}',
		'GET /api/2/contexts/{contextId}/scheme/export',
		'GET /api/2/contexts/{contextSlug}/{nodeSlug}',
		'GET /api/2/contexts/{contextSlug}/{nodeSlug}/{rowId}',
		'PATCH /api/2/contexts/{contextId}/menu/{itemId}',
		'PATCH /api/2/contexts/{contextId}/pages/{pageId}',
		'POST /api/2/contexts',
		'POST /api/2/contexts/{contextId}/menu',
		'POST /api/2/contexts/{contextId}/pages',
		'POST /api/2/contexts/{contextId}/scheme/import',
		'POST /api/2/contexts/{contextId}/scheme/preview-changes',
		'POST /api/2/contexts/{contextSlug}/{nodeSlug}',
		'PUT /api/2/contexts/{contextId}',
		'PUT /api/2/contexts/{contextId}/menu/order',
		'PUT /api/2/contexts/{contextId}/pages/{pageId}',
		'PUT /api/2/contexts/{contextId}/transfer',
		'PUT /api/2/contexts/{contextSlug}/{nodeSlug}/{rowId}',
	];

	/**
	 * Every api/2 route of an application, from routes.php and from the controller attributes.
	 *
	 * @return list<array{verb: string, url: string, controller: class-string, method: string}>
	 */
	public static function applicationRoutes(): array {
		$routes = [];
		foreach ((require __DIR__ . '/../../../appinfo/routes.php')['ocs'] as $route) {
			[$controller, $method] = explode('#', $route['name']);
			$routes[] = ['verb' => $route['verb'], 'url' => $route['url'], 'controller' => 'OCA\\Tables\\Controller\\' . $controller . 'Controller', 'method' => $method];
		}
		foreach (glob(__DIR__ . '/../../../lib/Controller/*.php') ?: [] as $file) {
			/** @var class-string $class */
			$class = 'OCA\\Tables\\Controller\\' . basename($file, '.php');
			foreach ((new \ReflectionClass($class))->getMethods() as $method) {
				foreach ($method->getAttributes(ApiRoute::class) as $attribute) {
					$route = $attribute->newInstance()->toArray();
					$routes[] = ['verb' => $route['verb'], 'url' => $route['url'], 'controller' => $class, 'method' => $method->getName()];
				}
			}
		}
		return array_values(array_filter($routes, static fn (array $route): bool => str_starts_with($route['url'], self::OLD) || str_starts_with($route['url'], self::NEW)));
	}

	public function testOnlyTheRoutesFromBeforeTheRenameRemainUnderContexts(): void {
		$old = [];
		foreach (self::applicationRoutes() as $route) {
			if (str_starts_with($route['url'], self::OLD)) {
				$old[] = $route['verb'] . ' ' . $route['url'];
			}
		}
		sort($old);
		$legacy = self::LEGACY;
		sort($legacy);
		$this->assertSame($legacy, $old, 'a route was added under ' . self::OLD . '; add it under ' . self::NEW . ' only');
	}

	public function testEveryContextsRouteHasAnApplicationsTwinOnTheSameMethod(): void {
		$routes = self::applicationRoutes();
		$targets = [];
		foreach ($routes as $route) {
			$targets[$route['verb'] . ' ' . $route['url']][] = $route['controller'] . '::' . $route['method'];
		}
		foreach ($routes as $route) {
			if (!str_starts_with($route['url'], self::OLD)) {
				continue;
			}
			$twin = $route['verb'] . ' ' . self::NEW . substr($route['url'], strlen(self::OLD));
			$this->assertContains($route['controller'] . '::' . $route['method'], $targets[$twin] ?? [], $twin . ' is missing or reaches another method');
		}
	}

	public function testEveryPermissionOfAnApplicationRouteFixesItsNodeType(): void {
		$checked = 0;
		foreach (self::applicationRoutes() as $route) {
			$method = new \ReflectionMethod($route['controller'], $route['method']);
			foreach ($method->getAttributes(RequirePermission::class) as $attribute) {
				$permission = $attribute->newInstance();
				if ($permission->getIdParam() !== 'contextId') {
					continue;
				}
				$this->assertSame('context', $permission->getType(), $route['controller'] . '::' . $route['method'] . ' reads its node type from the request');
				$checked++;
			}
		}
		$this->assertGreaterThan(0, $checked);
	}
}
