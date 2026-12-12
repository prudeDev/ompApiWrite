<?php

/**
 * @file plugins/generic/ompApiWrite/api/v1/submissions/PluginConfigController.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class PluginConfigController
 * @ingroup plugins_generic_ompApiWrite
 *
 * @brief Read and change the settings of the official OMP plugins the
 *        checklist depends on, and run the native XML export.
 *
 *        Only the plugins and settings listed in CATALOG can be touched:
 *        nothing else of the press configuration is reachable from here.
 *        Authorization (manager role + press) is enforced by the core
 *        PKPSubmissionHandler before these methods run.
 */

import('classes.core.Services');
import('plugins.generic.ompApiWrite.classes.OmpApiWriteJson');

class PluginConfigController {

	/** Plugins exposed: key => [category, plugin name, folder, settings => type]. */
	const CATALOG = array(
		'doi' => array(
			'category' => 'pubIds',
			'name' => 'doipubidplugin', 'dir' => 'doi',
			'settings' => array(
				'doiPrefix' => 'doiPrefix',
				'enablePublicationDoi' => 'bool',
				'enableChapterDoi' => 'bool',
				'enableRepresentationDoi' => 'bool',
				'enableSubmissionFileDoi' => 'bool',
				'doiSuffix' => 'suffix',
				'doiPublicationSuffixPattern' => 'string',
				'doiChapterSuffixPattern' => 'string',
				'doiRepresentationSuffixPattern' => 'string',
				'doiSubmissionFileSuffixPattern' => 'string',
			),
		),
		'googleScholar' => array('category' => 'generic', 'name' => 'googlescholarplugin', 'dir' => 'googleScholar', 'settings' => array()),
		'dublinCore' => array('category' => 'generic', 'name' => 'dublincoremetaplugin', 'dir' => 'dublinCoreMeta', 'settings' => array()),
		'webFeed' => array('category' => 'generic', 'name' => 'webfeedplugin', 'dir' => 'webFeed', 'settings' => array()),
		'acron' => array('category' => 'generic', 'name' => 'acronplugin', 'dir' => 'acron', 'settings' => array()),
	);

	/** DOI suffix modes of the OMP 3.3 DOI plugin. */
	const SUFFIX_MODES = array('default', 'pattern', 'customId');

	/**
	 * GET /submissions/books/config
	 *
	 * State of every plugin in CATALOG, plus the press-level OAI switch and
	 * the sitemap URL (the sitemap is core in OMP: always on).
	 */
	public function getConfig($slimRequest, $response, $args) {
		$request = Application::get()->getRequest();
		$context = $request->getContext();
		if (!$context) {
			return $response->withStatus(404)->withJsonError('api.404.resourceNotFound');
		}

		$plugins = array();
		foreach (array_keys(self::CATALOG) as $key) {
			$plugins[$key] = $this->pluginState($key, $context->getId());
		}

		$dispatcher = $request->getDispatcher();
		return $response->withJson(array(
			'plugins' => $plugins,
			'oai' => array(
				'enabled' => (bool) $context->getData('enableOai'),
				'url' => $dispatcher->url($request, ROUTE_PAGE, $context->getPath(), 'oai'),
			),
			'sitemap' => array(
				'enabled' => true,
				'url' => $dispatcher->url($request, ROUTE_PAGE, $context->getPath(), 'sitemap'),
			),
		), 200);
	}

	/**
	 * PUT /submissions/books/config/{plugin}
	 *
	 * Body (JSON), all optional:
	 *   enabled    bool
	 *   settings   { name: value } limited to the plugin's CATALOG settings
	 *
	 * {plugin} is a CATALOG key, or "oai" (only `enabled`).
	 */
	public function updateConfig($slimRequest, $response, $args) {
		$context = Application::get()->getRequest()->getContext();
		if (!$context) {
			return $response->withStatus(404)->withJsonError('api.404.resourceNotFound');
		}
		$key = $args['plugin'];
		if ($invalid = OmpApiWriteJson::invalid($slimRequest, $response)) return $invalid;
		$params = (array) $slimRequest->getParsedBody();

		if ($key === 'oai') {
			if ($unknown = $this->unknownFields($params, array('enabled'), array(), $response)) return $unknown;
			if (!array_key_exists('enabled', $params) || !is_bool($params['enabled'])) {
				return $response->withStatus(400)->withJson(array('enabled' => array(
					__('plugins.generic.ompApiWrite.config.bool', array('name' => 'enabled'))
				)));
			}
			$context = Services::get('context')->edit($context, array('enableOai' => $params['enabled']), Application::get()->getRequest());
			return $response->withJson(array('enabled' => (bool) $context->getData('enableOai')), 200);
		}

		if (!isset(self::CATALOG[$key])) {
			return $response->withStatus(404)->withJsonError('plugins.generic.ompApiWrite.config.unknownPlugin');
		}
		$plugin = $this->loadPlugin($key);
		if (!$plugin) {
			return $response->withStatus(404)->withJsonError('plugins.generic.ompApiWrite.config.notInstalled');
		}

		if ($unknown = $this->unknownFields($params, array('enabled', 'settings'), self::CATALOG[$key]['settings'], $response)) return $unknown;

		$errors = array();
		$updates = $this->readSettings($key, isset($params['settings']) ? $params['settings'] : array(), $errors);
		if (array_key_exists('enabled', $params) && !is_bool($params['enabled'])) {
			$errors['enabled'] = array(__('plugins.generic.ompApiWrite.config.bool', array('name' => 'enabled')));
		}
		if ($errors) {
			return $response->withStatus(400)->withJson($errors);
		}

		$contextId = $context->getId();
		foreach ($updates as $name => $value) {
			$plugin->updateSetting($contextId, $name, $value);
		}
		if (array_key_exists('enabled', $params)) {
			// setEnabled() stores site plugins (acron) under context 0
			$plugin->setEnabled($params['enabled']);
		}

		return $response->withJson($this->pluginState($key, $contextId), 200);
	}

	/**
	 * POST /submissions/books/export/native
	 *
	 * Body (JSON): submissionIds  list of book ids of this press (max 50).
	 * Returns the native XML of the OMP import/export plugin.
	 */
	public function exportNative($slimRequest, $response, $args) {
		$request = Application::get()->getRequest();
		$context = $request->getContext();
		if (!$context) {
			return $response->withStatus(404)->withJsonError('api.404.resourceNotFound');
		}

		if ($invalid = OmpApiWriteJson::invalid($slimRequest, $response)) return $invalid;
		$params = (array) $slimRequest->getParsedBody();
		$ids = isset($params['submissionIds']) ? $params['submissionIds'] : null;
		if (!is_array($ids) || !$ids || count($ids) > 50) {
			return $response->withStatus(400)->withJson(array('submissionIds' => array(
				__('plugins.generic.ompApiWrite.export.ids')
			)));
		}

		$submissionDao = DAORegistry::getDAO('SubmissionDAO');
		$clean = array();
		foreach ($ids as $id) {
			$submission = is_int($id) || ctype_digit((string) $id) ? $submissionDao->getById((int) $id) : null;
			if (!$submission || $submission->getContextId() != $context->getId()) {
				return $response->withStatus(404)->withJson(array('submissionIds' => array(
					__('plugins.generic.ompApiWrite.export.notFound', array('id' => (string) $id))
				)));
			}
			$clean[] = $submission->getId();
		}

		PluginRegistry::loadCategory('importexport');
		$native = PluginRegistry::getPlugin('importexport', 'NativeImportExportPlugin');
		if (!$native) {
			return $response->withStatus(404)->withJsonError('plugins.generic.ompApiWrite.config.notInstalled');
		}

		$xml = $native->exportSubmissions($clean, $context, $request->getUser());
		if ($xml instanceof DOMDocument) {
			$xml = $xml->saveXML();
		}
		if (!is_string($xml) || $xml === '') {
			return $response->withStatus(500)->withJsonError('plugins.generic.ompApiWrite.export.failed');
		}

		$body = $response->getBody();
		$body->write($xml);
		return $response
			->withHeader('Content-Type', 'application/xml; charset=utf-8')
			->withHeader('Content-Disposition', 'attachment; filename="native-' . date('Ymd-His') . '.xml"')
			->withBody($body);
	}

	/**
	 * Validate the settings sent for one plugin against its CATALOG entry.
	 *
	 * @return array name => normalized value
	 */
	public function readSettings($key, $settings, &$errors) {
		$allowed = self::CATALOG[$key]['settings'];
		$out = array();
		if (!is_array($settings)) {
			$errors['settings'] = array(__('plugins.generic.ompApiWrite.config.settings'));
			return $out;
		}
		foreach ($settings as $name => $value) {
			if (!isset($allowed[$name])) {
				$errors['settings.' . $name] = array(__('plugins.generic.ompApiWrite.config.unknownSetting', array('name' => $name)));
				continue;
			}
			$type = $allowed[$name];
			$ok = true;
			switch ($type) {
				case 'bool':
					$ok = is_bool($value);
					break;
				case 'doiPrefix':
					$ok = is_string($value) && preg_match('/^10\.\d{4,9}$/', $value);
					break;
				case 'suffix':
					$ok = in_array($value, self::SUFFIX_MODES, true);
					break;
				default:
					$ok = is_string($value) && strlen($value) <= 255;
					if ($ok) {
						$value = trim($value);
					}
			}
			if (!$ok) {
				$errors['settings.' . $name] = array(__('plugins.generic.ompApiWrite.config.' . ($type === 'string' ? 'string' : $type), array(
					'name' => $name,
					'values' => implode(', ', self::SUFFIX_MODES),
				)));
				continue;
			}
			$out[$name] = $value;
		}
		return $out;
	}

	/**
	 * Installed/enabled state and current settings of one CATALOG plugin.
	 */
	protected function pluginState($key, $contextId) {
		$plugin = $this->loadPlugin($key);
		if (!$plugin) {
			return array('installed' => false, 'enabled' => false, 'settings' => (object) array());
		}
		$settings = array();
		foreach (self::CATALOG[$key]['settings'] as $name => $type) {
			$value = $plugin->getSetting($contextId, $name);
			$settings[$name] = $type === 'bool' ? (bool) $value : $value;
		}
		return array(
			'installed' => true,
			'enabled' => (bool) $plugin->getEnabled(),
			'settings' => (object) $settings,
		);
	}

	/**
	 * 400 when the body has fields this endpoint does not read, or none of
	 * the ones it does: without this the call answers 200 having saved nothing.
	 *
	 * @param $allowed array top-level fields read by the endpoint
	 * @param $settings array settings of the plugin, to point at "settings"
	 *   when one of them is sent at the top level
	 * @return Response|null
	 */
	protected function unknownFields($params, $allowed, $settings, $response) {
		$errors = array();
		foreach (array_keys($params) as $name) {
			if (in_array($name, $allowed, true)) continue;
			$errors[$name] = array(isset($settings[$name])
				? __('plugins.generic.ompApiWrite.config.insideSettings', array('name' => $name))
				: __('plugins.generic.ompApiWrite.config.unknownField', array('name' => $name)));
		}
		if (!$errors && !array_intersect($allowed, array_keys($params))) {
			$errors['body'] = array(__('plugins.generic.ompApiWrite.config.empty', array('fields' => implode(', ', $allowed))));
		}
		return $errors ? $response->withStatus(400)->withJson($errors) : null;
	}

	/**
	 * @return Plugin|null
	 */
	protected function loadPlugin($key) {
		$entry = self::CATALOG[$key];
		// Disabled plugins are not loaded by OJS/OMP: load this one from its folder
		$plugin = PluginRegistry::getPlugin($entry['category'], $entry['name']);
		return $plugin ?: PluginRegistry::loadPlugin($entry['category'], $entry['dir']);
	}
}
