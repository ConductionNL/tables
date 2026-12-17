<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Search;

/**
 * Words too common to search for, per language. Only words of at least three letters matter, as
 * shorter ones are not indexed anyway.
 */
final class StopWords {
	private const BY_LANGUAGE = [
		'en' => ['the', 'and', 'for', 'are', 'but', 'not', 'you', 'all', 'any', 'can', 'had', 'her', 'was', 'one', 'our', 'out', 'has', 'his', 'how', 'its', 'who', 'did', 'yes', 'with', 'this', 'that', 'from', 'they', 'have', 'were', 'been', 'their', 'there', 'which', 'would', 'about', 'into', 'than', 'then', 'them', 'these', 'those', 'what', 'when', 'where', 'will', 'your'],
		'nl' => ['het', 'een', 'van', 'dat', 'die', 'niet', 'zijn', 'met', 'voor', 'maar', 'als', 'ook', 'aan', 'bij', 'nog', 'door', 'over', 'naar', 'dan', 'zou', 'wat', 'heb', 'hij', 'zij', 'wij', 'jij', 'ons', 'uit', 'tot', 'kan', 'hun', 'deze', 'dit', 'werd', 'wordt', 'heeft', 'hebben', 'waren', 'onder', 'tegen', 'omdat', 'want'],
		'de' => ['der', 'die', 'das', 'und', 'den', 'dem', 'des', 'ein', 'eine', 'einen', 'einem', 'einer', 'nicht', 'mit', 'sich', 'auf', 'für', 'ist', 'von', 'auch', 'als', 'wie', 'aus', 'bei', 'nach', 'noch', 'aber', 'oder', 'wenn', 'zum', 'zur', 'sind', 'war', 'hat', 'wird', 'werden', 'sein', 'über', 'unter', 'durch', 'diese', 'dieser'],
		'fr' => ['les', 'des', 'une', 'est', 'que', 'qui', 'dans', 'pour', 'pas', 'par', 'sur', 'avec', 'son', 'ses', 'aux', 'mais', 'ont', 'cette', 'ces', 'elle', 'nous', 'vous', 'ils', 'elles', 'leur', 'leurs', 'été', 'être', 'sont', 'comme', 'tout', 'plus', 'sans', 'sous', 'entre'],
	];

	/**
	 * @return list<string>
	 */
	public static function forLanguage(string $language): array {
		return self::BY_LANGUAGE[$language] ?? [];
	}
}
