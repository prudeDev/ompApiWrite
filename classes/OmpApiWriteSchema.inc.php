<?php

/**
 * @file plugins/generic/ompApiWrite/classes/OmpApiWriteSchema.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class OmpApiWriteSchema
 * @ingroup plugins_generic_ompApiWrite
 *
 * @brief Properties ECORFAN adds to OMP objects, stored in OMP's own
 *        *_settings tables. this plugin writes them; ompIntegraciones
 *        and the theme read them. Every plugin that uses them registers the same
 *        definitions, and a property already added by another plugin is left
 *        untouched, so the load order does not matter.
 *
 *        author:      rorId, creditRoles, orcidAuthenticated
 *        publication: funders, crossmarkUpdates
 */

import('plugins.generic.ompApiWrite.classes.OmpApiWriteDoi');

class OmpApiWriteSchema {

	/** The 14 CRediT roles, as Crossref names them. */
	const CREDIT_ROLES = array(
		'conceptualization', 'data-curation', 'formal-analysis', 'funding-acquisition',
		'investigation', 'methodology', 'project-administration', 'resources', 'software',
		'supervision', 'validation', 'visualization', 'writing-original-draft', 'writing-review-editing',
	);

	/** Crossmark update types accepted by Crossref. */
	const CROSSMARK_UPDATE_TYPES = array(
		'addendum', 'clarification', 'correction', 'corrigendum', 'erratum', 'expression_of_concern',
		'new_edition', 'new_version', 'partial_retraction', 'removal', 'retraction', 'withdrawal',
	);

	/**
	 * Register the schema hooks.
	 */
	public static function register() {
		HookRegistry::register('Schema::get::author', array('OmpApiWriteSchema', 'author'));
		HookRegistry::register('Schema::get::publication', array('OmpApiWriteSchema', 'publication'));
	}

	/**
	 * Hook callback for 'Schema::get::author'.
	 */
	public static function author($hookName, $args) {
		$schema = $args[0];
		self::add($schema, 'rorId', array(
			'type' => 'string',
			'description' => 'ROR of the affiliation, as https://ror.org/xxxxxxxxx',
			'validation' => array('nullable'),
		));
		self::add($schema, 'creditRoles', array(
			'type' => 'array',
			'description' => 'CRediT roles of the author',
			'items' => array('type' => 'string'),
		));
		self::add($schema, 'orcidAuthenticated', array(
			'type' => 'boolean',
			'description' => 'The ORCID iD was confirmed by the author through ORCID OAuth',
			'validation' => array('nullable'),
		));
		return false;
	}

	/**
	 * Hook callback for 'Schema::get::publication'.
	 */
	public static function publication($hookName, $args) {
		$schema = $args[0];
		self::add($schema, 'funders', array(
			'type' => 'array',
			'description' => 'Funders: name, Funder Registry DOI and award numbers',
			'items' => array(
				'type' => 'object',
				'properties' => array(
					'name' => array('type' => 'string'),
					'funderId' => array('type' => 'string'),
					'awards' => array('type' => 'array', 'items' => array('type' => 'string')),
				),
			),
		));
		self::add($schema, 'crossmarkUpdates', array(
			'type' => 'array',
			'description' => 'Crossmark updates (erratum, retraction…) that this publication applies to other DOIs',
			'items' => array(
				'type' => 'object',
				'properties' => array(
					'type' => array('type' => 'string'),
					'doi' => array('type' => 'string'),
					'date' => array('type' => 'string'),
				),
			),
		));
		return false;
	}

	//
	// Reading the values sent to the API
	//

	/**
	 * ROR of an affiliation: accepts "https://ror.org/03yrm5c26", "ror.org/…"
	 * or the bare id, and returns the full URL.
	 *
	 * @return string|null|false null to clear it, false when not valid
	 */
	public static function readRor($value) {
		if ($value === null || trim((string) $value) === '') {
			return null;
		}
		$id = preg_replace('#^(?:https?://)?(?:www\.)?ror\.org/#i', '', trim((string) $value));
		if (!preg_match('/^0[a-hj-km-np-tv-z0-9]{6}[0-9]{2}$/i', $id)) {
			return false;
		}
		return 'https://ror.org/' . strtolower($id);
	}

	/**
	 * CRediT roles: accepts the Crossref ids ("writing-original-draft") or the
	 * English names ("Writing – original draft").
	 *
	 * @param mixed $value
	 * @param array $invalid (out) values not recognized
	 * @return array the ids, without repeats
	 */
	public static function readCreditRoles($value, &$invalid) {
		$invalid = array();
		$roles = array();
		foreach (is_array($value) ? $value : ($value === null || $value === '' ? array() : array($value)) as $role) {
			$id = strtolower(trim(preg_replace('/[^a-z]+/i', '-', (string) $role), '-'));
			if (in_array($id, self::CREDIT_ROLES, true)) {
				$roles[$id] = $id;
			} else {
				$invalid[] = (string) $role;
			}
		}
		return array_values($roles);
	}

	/**
	 * Funders: [{name, funderId?, awards?}]. funderId accepts the Funder
	 * Registry DOI in any form or only its number (10.13039/ is added).
	 *
	 * @param array $errors (out) messages
	 * @return array
	 */
	public static function readFunders($value, &$errors) {
		$errors = array();
		$funders = array();
		if ($value === null || $value === '') {
			return $funders;
		}
		if (!is_array($value)) {
			$errors[] = __('plugins.generic.ompApiWrite.funders.invalid');
			return $funders;
		}
		foreach (array_values($value) as $i => $funder) {
			$n = $i + 1;
			if (is_string($funder)) $funder = array('name' => $funder);
			if (!is_array($funder) || trim((string) (isset($funder['name']) ? $funder['name'] : '')) === '') {
				$errors[] = __('plugins.generic.ompApiWrite.funders.name', array('n' => $n));
				continue;
			}
			$funderId = null;
			if (isset($funder['funderId']) && trim((string) $funder['funderId']) !== '') {
				$funderId = OmpApiWriteDoi::normalize($funder['funderId']);
				if (preg_match('/^\d+$/', $funderId)) $funderId = '10.13039/' . $funderId;
				if (!preg_match('#^10\.13039/\S+$#', $funderId)) {
					$errors[] = __('plugins.generic.ompApiWrite.funders.funderId', array('n' => $n));
					continue;
				}
			}
			$awards = isset($funder['awards']) ? (array) $funder['awards'] : array();
			$awards = array_values(array_filter(array_map('trim', array_map('strval', $awards)), 'strlen'));
			$funders[] = array('name' => trim((string) $funder['name']), 'funderId' => $funderId, 'awards' => $awards);
		}
		return $funders;
	}

	/**
	 * Crossmark updates: [{type, doi, date (YYYY-MM-DD)}].
	 *
	 * @param array $errors (out) messages
	 * @return array
	 */
	public static function readCrossmarkUpdates($value, &$errors) {
		$errors = array();
		$updates = array();
		if ($value === null || $value === '') {
			return $updates;
		}
		if (!is_array($value)) {
			$errors[] = __('plugins.generic.ompApiWrite.crossmark.invalid');
			return $updates;
		}
		foreach (array_values($value) as $i => $update) {
			$n = $i + 1;
			$type = is_array($update) && isset($update['type']) ? strtolower(trim((string) $update['type'])) : '';
			$doi = is_array($update) && isset($update['doi']) ? OmpApiWriteDoi::normalize($update['doi']) : null;
			$date = is_array($update) && isset($update['date']) ? trim((string) $update['date']) : '';
			$parsed = DateTime::createFromFormat('Y-m-d', $date);
			if (!in_array($type, self::CROSSMARK_UPDATE_TYPES, true)
					|| !$doi || !preg_match('#^10\.\d{4,9}/\S+$#', $doi)
					|| !$parsed || $parsed->format('Y-m-d') !== $date) {
				$errors[] = __('plugins.generic.ompApiWrite.crossmark.item', array('n' => $n, 'types' => implode(', ', self::CROSSMARK_UPDATE_TYPES)));
				continue;
			}
			$updates[] = array('type' => $type, 'doi' => $doi, 'date' => $date);
		}
		return $updates;
	}

	/**
	 * Add a property unless another plugin already did.
	 */
	protected static function add($schema, $name, $definition) {
		if (!isset($schema->properties->{$name})) {
			$schema->properties->{$name} = json_decode(json_encode($definition));
		}
	}
}
