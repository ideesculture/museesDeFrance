<?php
/**
 * migrate_element_to_is_lib.php
 *
 * PURE helpers extracted from migrate_element_to_is.php so they can be unit
 * tested without a CollectiveAccess install and without a database.
 *
 * This file MUST stay side-effect free (no I/O, no DB, no globals): it is
 * required both by the migration script and by migrate_element_to_is.test.php.
 *
 * The three families of helpers map onto the three defects the test suite
 * guards against:
 *
 *   1. SQL builders — every statement that selects/updates the values of a
 *      metadata element MUST filter on `ca_attribute_values.element_id`
 *      (av.element_id), NEVER on `ca_attributes.element_id` (a.element_id).
 *      For a container, ca_attributes.element_id holds the PARENT container id
 *      while ca_attribute_values.element_id holds the sub-element id, so a
 *      filter on a.element_id silently returns 0 row for every sub-element.
 *
 *   2. Value formatting / fallback — a term missing from the thesaurus is
 *      stored as free text "label||" (empty URI). The numeric item_id must
 *      NEVER reach value_longtext1: that is precisely what CollectiveAccess'
 *      ListAttributeValue::parseValue() stores there
 *      ('value_longtext1' => (int)$item_id), i.e. the pre-migration state, and
 *      a row left in that state after the migration is an orphan.
 *
 *   3. Soft-deleted records — inclusion/exclusion must be an explicit,
 *      announced decision, never an accident.
 *
 * @package museesDeFrance
 */

# ----------------------------------------------------------------------
# Label / value helpers
# ----------------------------------------------------------------------

/**
 * Normalize a label for label-mode matching:
 * decode HTML entities, trim, lowercase, strip accents, collapse whitespace.
 */
function mig_normalize(string $s): string {
	$s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	$s = trim($s);
	$s = mb_strtolower($s, 'UTF-8');
	$from = ['à', 'â', 'ä', 'é', 'è', 'ê', 'ë', 'î', 'ï', 'ô', 'ö', 'ù', 'û', 'ü', 'ç', 'œ', 'æ', '’'];
	$to   = ['a', 'a', 'a', 'e', 'e', 'e', 'e', 'i', 'i', 'o', 'o', 'u', 'u', 'u', 'c', 'oe', 'ae', "'"];
	$s = str_replace($from, $to, $s);
	$s = preg_replace('/\s+/u', ' ', $s);
	return trim((string)$s);
}

/**
 * Decode + trim only (human-readable free-text label, no &amp;).
 */
function mig_decode(string $s): string {
	return trim(html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

/**
 * True when the string is a bare integer, i.e. the numeric residual left by
 * ListAttributeValue::parseValue() in value_longtext1. Such a value is NEVER a
 * legitimate migrated label.
 */
function mig_is_numeric_residual($v): bool {
	if ($v === null) { return false; }
	return (bool)preg_match('/^[0-9]+$/', (string)$v);
}

/**
 * Build the CA InformationService value string "label|idno|uri".
 * The idno segment is ALWAYS empty (Opentheso ids are non-numeric and CA maps
 * that segment onto the DECIMAL column value_decimal1).
 *
 * A pipe inside the label would break the encoding -> replaced by '/';
 * a pipe inside the URI is simply dropped.
 */
function mig_build_is_value(string $label, string $uri): string {
	return str_replace('|', '/', $label) . '||' . str_replace('|', '', $uri);
}

/**
 * Free-text fallback label for a list item that has no counterpart in the
 * thesaurus.
 *
 * Order: preferred list-item label (already locale-ordered by the caller),
 * then the item idno when it is not itself numeric. The numeric item_id is
 * NEVER an acceptable answer: returning '' instead makes the caller flag the
 * item as an anomaly, which blocks --apply.
 *
 * @param string|null $preferred_label name_singular of the preferred
 *        ca_list_item_labels row for the item, in the best available locale
 * @param string|null $idno            ca_list_items.idno
 * @return string the label to store, or '' when none could be derived
 */
function mig_fallback_label(?string $preferred_label, ?string $idno): string {
	$label = mig_decode((string)$preferred_label);
	if ($label !== '' && !mig_is_numeric_residual($label)) { return $label; }

	$idno = mig_decode((string)$idno);
	if ($idno !== '' && !mig_is_numeric_residual($idno)) { return $idno; }

	return '';
}

/**
 * Expected final state of a migrated ca_attribute_values row.
 * value_decimal1 and value_blob are reset: the List payload must not survive.
 */
function mig_expected_row(string $label, string $uri): array {
	return [
		'value_longtext1' => str_replace('|', '/', $label),
		'value_longtext2' => str_replace('|', '', $uri),
		'item_id'         => null,
	];
}

/**
 * Compare a row read back from the database with the expected final state.
 * Used after the CollectiveAccess model write to detect the rows the model
 * path silently did not rewrite (see mig_row_residual_reason()).
 */
function mig_row_matches_expected(array $row, array $expected): bool {
	if (!array_key_exists('item_id', $row) || $row['item_id'] !== null) { return false; }
	if ((string)($row['value_longtext1'] ?? '') !== (string)$expected['value_longtext1']) { return false; }
	if ((string)($row['value_longtext2'] ?? '') !== (string)$expected['value_longtext2']) { return false; }
	return true;
}

/**
 * Human-readable reason why a row is still a residual, or '' when it is clean.
 *   hybrid  : item_id still set alongside a text payload
 *   orphan  : item_id NULL but value_longtext1 still the numeric item_id
 */
function mig_row_residual_reason(array $row): string {
	$has_text = (($row['value_longtext1'] ?? '') !== null) && ((string)($row['value_longtext1'] ?? '') !== '');
	if (($row['item_id'] ?? null) !== null && $has_text) { return 'hybrid'; }
	if (($row['item_id'] ?? null) === null && mig_is_numeric_residual($row['value_longtext1'] ?? null)) { return 'orphan'; }
	return '';
}

# ----------------------------------------------------------------------
# Soft-deleted records
# ----------------------------------------------------------------------

/**
 * Should a value carried by a soft-deleted record be migrated?
 *
 * Default is YES: an orphan value on a deleted record is still a value, and
 * leaving it behind guarantees a hybrid row (item_id + a dangling list_id) once
 * the element has become an InformationService. --exclude-deleted opts out, and
 * the excluded count is then announced in the report.
 */
function mig_should_migrate_deleted(bool $is_deleted, bool $exclude_deleted): bool {
	if (!$is_deleted) { return true; }
	return !$exclude_deleted;
}

# ----------------------------------------------------------------------
# SQL builders — ALL of them filter on av.element_id
# ----------------------------------------------------------------------

/**
 * Every value row of the element, with its owning (table_num, row_id).
 * Joined FROM ca_attribute_values so the filter can only be av.element_id.
 */
function mig_sql_scan_values(): string {
	return "SELECT a.table_num, a.row_id, a.attribute_id,
	               av.value_id, av.item_id,
	               av.value_longtext1, av.value_longtext2, av.value_decimal1
	        FROM ca_attribute_values av
	        JOIN ca_attributes a ON a.attribute_id = av.attribute_id
	        WHERE av.element_id = ? AND av.item_id IS NOT NULL
	        ORDER BY a.table_num, a.row_id, av.value_id";
}

/**
 * Distinct records carrying at least one value of the element.
 * DEFECT 1 was here: the filter used to be `a.element_id = ?`, which returns 0
 * record for any container sub-element (techniques 269/parent 268,
 * materiaux 267/266, joconde_denomination 645/644).
 */
function mig_sql_workload_records(): string {
	return "SELECT DISTINCT a.table_num, a.row_id
	        FROM ca_attribute_values av
	        JOIN ca_attributes a ON a.attribute_id = av.attribute_id
	        WHERE av.element_id = ? AND av.item_id IS NOT NULL
	        ORDER BY a.table_num, a.row_id";
}

/**
 * Count of value rows, by item_id nullity. Same column as the record counter so
 * the two figures in the report can never contradict each other.
 */
function mig_sql_count_values(bool $item_id_is_null): string {
	return "SELECT COUNT(*) AS n FROM ca_attribute_values av
	        WHERE av.element_id = ? AND av.item_id IS " . ($item_id_is_null ? 'NULL' : 'NOT NULL');
}

/**
 * Distinct item_ids used by the element's values. LEFT JOIN on ca_list_items so
 * a value pointing at a vanished list item still shows up (and is flagged)
 * instead of silently disappearing from the mapping.
 */
function mig_sql_distinct_items(): string {
	return "SELECT DISTINCT av.item_id, li.idno
	        FROM ca_attribute_values av
	        LEFT JOIN ca_list_items li ON li.item_id = av.item_id
	        WHERE av.element_id = ? AND av.item_id IS NOT NULL
	        ORDER BY av.item_id";
}

/**
 * Preferred label of a list item, best locale first.
 * Bound parameters: item_id, preferred locale_id.
 */
function mig_sql_item_label(): string {
	return "SELECT lil.name_singular, lil.name_plural, lil.locale_id
	        FROM ca_list_item_labels lil
	        WHERE lil.item_id = ? AND lil.is_preferred = 1
	        ORDER BY (lil.locale_id = ?) DESC, lil.locale_id ASC
	        LIMIT 1";
}

/**
 * Rewrite one value row in place (container sub-elements, soft-deleted records,
 * dangling records, and repair of rows the model path did not write).
 */
function mig_sql_rewrite_value(): string {
	return "UPDATE ca_attribute_values
	        SET value_longtext1 = ?, value_longtext2 = ?, value_decimal1 = NULL, value_blob = NULL, item_id = NULL
	        WHERE value_id = ?";
}

/**
 * Read back migrated rows for verification.
 */
function mig_sql_read_values(int $n_placeholders): string {
	$n = max(1, $n_placeholders);
	$ph = implode(',', array_fill(0, $n, '?'));
	return "SELECT av.value_id, av.item_id, av.value_longtext1, av.value_longtext2
	        FROM ca_attribute_values av
	        WHERE av.value_id IN ($ph)";
}

/**
 * Final integrity assertions, across ALL tables, for the element.
 */
function mig_sql_hybrid_check(): string {
	return "SELECT COUNT(*) AS n FROM ca_attribute_values av
	        WHERE av.element_id = ? AND av.item_id IS NOT NULL";
}

function mig_sql_orphan_check(): string {
	return "SELECT COUNT(*) AS n FROM ca_attribute_values av
	        WHERE av.element_id = ? AND av.item_id IS NULL
	          AND av.value_longtext1 REGEXP '^[0-9]+$'";
}

# ----------------------------------------------------------------------
# Backups
# ----------------------------------------------------------------------

/**
 * mysqldump --where clause for ca_attribute_values.
 */
function mig_dump_where_attribute_values(int $element_id): string {
	return 'element_id = ' . (int)$element_id;
}

/**
 * mysqldump --where clause for ca_attributes.
 *
 * DEFECT 1 again: `element_id = N` dumps NOTHING useful for a container
 * sub-element, because ca_attributes.element_id is the parent container. The
 * attributes actually touched are the ones referenced by the element's value
 * rows.
 */
function mig_dump_where_attributes(int $element_id): string {
	return 'attribute_id IN (SELECT attribute_id FROM ca_attribute_values WHERE element_id = ' . (int)$element_id . ')';
}

/**
 * One restore statement putting a value row back exactly as it was read.
 * $row keys: value_id, item_id, value_longtext1, value_longtext2, value_decimal1.
 */
function mig_backup_statement(array $row): string {
	$q = static function ($v): string {
		if ($v === null || $v === '') { return $v === null ? 'NULL' : "''"; }
		return "'" . str_replace(["\\", "'", "\n", "\r"], ["\\\\", "\\'", "\\n", "\\r"], (string)$v) . "'";
	};
	$n = static function ($v): string {
		return ($v === null || $v === '') ? 'NULL' : (string)(0 + $v);
	};
	return "UPDATE ca_attribute_values SET"
		. " value_longtext1 = " . $q($row['value_longtext1'] ?? null) . ","
		. " value_longtext2 = " . $q($row['value_longtext2'] ?? null) . ","
		. " value_decimal1 = "  . $n($row['value_decimal1'] ?? null) . ","
		. " item_id = "         . $n($row['item_id'] ?? null)
		. " WHERE value_id = "  . (int)$row['value_id'] . ";";
}
