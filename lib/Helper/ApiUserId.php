<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Helper;

/**
 * The user id the app container hands to its controllers and services.
 *
 * The controllers of api/2 routes that need a signed in user take the user id as
 * a string. Without a session Nextcloud gives null, so such a controller cannot be
 * built and the call ends in a 500 before the security middleware runs. On those
 * routes an empty id lets the controller be built, and the middleware then refuses
 * the call with 401. Public routes and everything outside api/2 keep null.
 */
class ApiUserId {
	private const API_PREFIX = '/apps/tables/api/2/';
	private const PUBLIC_PREFIX = '/apps/tables/api/2/public/';

	public static function resolve(?string $sessionUserId, string|false|null $pathInfo): ?string {
		if ($sessionUserId !== null) {
			return $sessionUserId;
		}
		if (!is_string($pathInfo) || !str_starts_with($pathInfo, self::API_PREFIX) || str_starts_with($pathInfo, self::PUBLIC_PREFIX)) {
			return null;
		}
		return '';
	}
}
