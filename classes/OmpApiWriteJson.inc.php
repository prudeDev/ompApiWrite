<?php

/**
 * @file plugins/generic/ompApiWrite/classes/OmpApiWriteJson.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class OmpApiWriteJson
 * @ingroup plugins_generic_ompApiWrite
 *
 * @brief Rejects a JSON body that cannot be read. Without this check Slim
 *        returns an empty body, and the endpoint would answer 200 having
 *        saved nothing.
 */

class OmpApiWriteJson {

	/**
	 * @return Response|null a 400 response, or null when the body can be read
	 *   (not JSON, empty, or valid JSON)
	 */
	public static function invalid($slimRequest, $response) {
		$type = strtolower($slimRequest->getHeaderLine('Content-Type'));
		if (strpos($type, 'json') === false) {
			return null;
		}
		$raw = trim((string) $slimRequest->getBody());
		if ($raw === '') {
			return null;
		}
		json_decode($raw, true);
		if (json_last_error() === JSON_ERROR_NONE) {
			return null;
		}
		return $response->withStatus(400)->withJson(array(
			'error' => 'invalidJson',
			'errorMessage' => __('plugins.generic.ompApiWrite.invalidJson', array('detail' => json_last_error_msg())),
		));
	}
}
