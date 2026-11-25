<?php
/**
 * migrate_element_to_is.php
 *
 * PARAMETRIC generalization of migrate_domaine_to_is.php.
 *
 * Convert an arbitrary List-datatype (3) metadata element into an
 * InformationService datatype (20) served by the `SMFThesaurus` plugin, and
 * migrate its existing List values to the IS storage format without loss.
 *
 * Two matching modes for ca_list_items -> Opentheso concept:
 *   --match idno   : legacy behaviour (as migrate_domaine_to_is.php) — match
 *                    ca_list_items.idno against concept `id`.
 *   --match label  : (default) match the item's preferred label (normalized)
 *                    against the thesaurus prefLabel AND altLabels (normalized).
 *                    On match, the stored label is the CANONICAL Opentheso
 *                    prefLabel + URI. On miss, the stored label is the local
 *                    decoded+trimmed label (free text, empty URI).
 *
 * MODES
 *   --check     (DEFAULT when neither --dry-run nor --apply is given, and
 *                ALWAYS run before --apply) — simulates the WHOLE migration
 *                (mapping, fallbacks, per-row target state, soft-deleted and
 *                dangling records, counters) and writes NOTHING. Refuses to let
 *                --apply proceed if a single residual row would be produced.
 *                Exit code 0 = safe to apply, 2 = anomalies detected.
 *   --dry-run   legacy alias of --check (writes nothing either).
 *   --apply     performs the migration, inside ONE InnoDB transaction, with a
 *               SQL restore file written before the first write and a ROLLBACK
 *               on any anomaly found by the in-transaction verification.
 *
 * SAFETY
 *   - Refuses to run unless the DB configured under --base-dir matches --database.
 *   - Every statement filters on ca_attribute_values.element_id (av.element_id),
 *     NEVER ca_attributes.element_id — see DEFECT 1 below.
 *   - The write phase AND its verification run inside a single transaction; the
 *     commit happens only once 0 hybrid / 0 orphaned rows have been asserted.
 *   - Each value row is read back after the CollectiveAccess model write and
 *     repaired by scoped SQL when the model silently did not write it — see
 *     DEFECT 2 below. item_id is reset to NULL only on rows verified as
 *     rewritten.
 *   - Soft-deleted and dangling records are handled explicitly and counted.
 *   - Backups named by element_id; NEVER overwrites an existing backup.
 *
 * THE THREE DEFECTS THIS VERSION FIXES
 *   DEFECT 1 — the workload discovery filtered on `a.element_id` (ca_attributes).
 *     For a container, ca_attributes.element_id is the PARENT container and
 *     ca_attribute_values.element_id is the SUB-ELEMENT, so the discovery found
 *     0 record for techniques (269, parent 268), materiaux (267/266) and
 *     joconde_denomination (645/644) while the value counter (on av.element_id)
 *     saw 5 795 rows: in --apply the element would have been converted to
 *     InformationService without a single value migrated. Every statement now
 *     filters on av.element_id (see migrate_element_to_is_lib.php).
 *
 *   DEFECT 2 — the free-text fallback stored the NUMERIC item_id instead of the
 *     label. The numeric payload is not invented by this script: CollectiveAccess'
 *     ListAttributeValue::parseValue() stores `'value_longtext1' => (int)$item_id`,
 *     so EVERY un-migrated list value already carries its item_id as text. The
 *     residue therefore appears whenever the InformationService write does not
 *     land while step [4c] resets item_id anyway: the row keeps the numeric text
 *     and loses its item_id, becoming an orphan. The model path can silently not
 *     write a value (ca_attributes::editAttribute skips a value whose
 *     ca_attribute_values::load() fails; InformationServiceAttributeValue::parseValue()
 *     returns `_dont_save` and editValue() reports success without writing;
 *     BaseModelWithAttributes::editAttribute() queues nothing when it believes
 *     nothing changed), and a record that cannot be loaded at all (dangling
 *     row_id) never gets written either. Fixes: the fallback is now the item's
 *     preferred label from ca_list_item_labels (locale-ordered) and never the
 *     item_id; every touched row is read back inside the transaction and
 *     repaired by scoped SQL; item_id is nulled only on verified rows.
 *
 *   DEFECT 3 — the final verification ran AFTER the commit, so its ABORT undid
 *     nothing. It now runs inside the transaction, and --check predicts the same
 *     anomalies with no write at all.
 *
 * The value written through the CA model API is "label|idno(empty)|uri" i.e.
 * "label||uri" for a matched concept, or "label||" for free text. Opentheso ids
 * are non-numeric so the idno segment is ALWAYS empty (CA maps it onto the
 * DECIMAL column value_decimal1).
 *
 * Usage:
 *   php migrate_element_to_is.php --element epoque --thesaurus th289 \
 *       --base-dir /var/www/<inst>/providence --database <db>                   # --check
 *   php migrate_element_to_is.php --element techniques --thesaurus th285 ... --apply
 *
 * @package museesDeFrance
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

# ----------------------------------------------------------------------
# Constants / configuration
# ----------------------------------------------------------------------
const OBJECTS_TABLE_NUM = 57;   // ca_objects (reindex hint only)
const IS_DATATYPE       = 20;   // InformationService
const IS_SERVICE        = 'SMFThesaurus';
// Thesaurus stores ship alongside this script inside the plugin (portable, no hard-coded install path).
define('STORE_DIR', dirname(__DIR__) . '/assets/thesauri');
// CA_BASE_DIR, EXPECTED_DB and SCRATCHPAD are defined from CLI args below (--base-dir / --database / --backup-dir).

require_once(__DIR__ . '/migrate_element_to_is_lib.php');

function out(string $s): void { fwrite(STDOUT, $s . "\n"); }
function err(string $s): void { fwrite(STDERR, $s . "\n"); }
function abort(string $s): void { err("ABORT: " . $s); exit(1); }

# ----------------------------------------------------------------------
# CLI options
# ----------------------------------------------------------------------
$opts = getopt('', [
	'element:', 'thesaurus:', 'match:', 'base-dir:', 'database:', 'backup-dir:', 'backup:',
	'dry-run', 'check', 'apply', 'exclude-deleted',
]);

$element_code    = isset($opts['element'])   ? trim((string)$opts['element'])   : '';
$thesaurus       = isset($opts['thesaurus']) ? trim((string)$opts['thesaurus']) : '';
$match_mode      = isset($opts['match'])     ? strtolower(trim((string)$opts['match'])) : 'label';
$apply           = isset($opts['apply']);
$dry_run         = isset($opts['dry-run']);
$exclude_deleted = isset($opts['exclude-deleted']);
// --check is the default whenever neither --dry-run nor --apply is given, it is
// ALWAYS run before --apply, and --dry-run is kept as a legacy alias for it:
// every non-apply mode writes nothing but the backups.
$mode            = $apply ? 'APPLY' : 'CHECK';

if ($apply && $dry_run) { abort("--apply and --dry-run are mutually exclusive."); }
if ($element_code === '') { abort("--element <code> is required (e.g. --element epoque)."); }
if ($thesaurus === '')    { abort("--thesaurus <thNNN> is required (e.g. --thesaurus th289)."); }
if (!in_array($match_mode, ['idno', 'label'], true)) {
	abort("--match must be 'idno' or 'label' (got '$match_mode').");
}
if (!preg_match('/^th\d+$/', $thesaurus)) {
	abort("--thesaurus must look like thNNN (got '$thesaurus').");
}
$store_path = STORE_DIR . '/' . $thesaurus . '.json';

# Instance-specific paths / target DB — required, so the script can never guess the wrong install or DB.
$ca_base_dir = isset($opts['base-dir']) ? rtrim(trim((string)$opts['base-dir']), '/') : '';
$expected_db = isset($opts['database']) ? trim((string)$opts['database']) : '';
if ($ca_base_dir === '') { abort("--base-dir <path> is required (Providence install root, e.g. /var/www/.../providence)."); }
if ($expected_db === '') { abort("--database <name> is required (the exact DB you intend to migrate — explicit guard against wrong target)."); }
if (!is_readable($ca_base_dir . '/setup.php')) { abort("setup.php not readable under --base-dir: $ca_base_dir"); }
define('CA_BASE_DIR', $ca_base_dir);
define('EXPECTED_DB', $expected_db);
define('SCRATCHPAD', isset($opts['backup-dir']) ? rtrim(trim((string)$opts['backup-dir']), '/') : (sys_get_temp_dir() . '/museesdefrance_migration'));
$backup_file = isset($opts['backup']) ? trim((string)$opts['backup']) : '';

out("=====================================================================");
out(sprintf(" migrate_element_to_is.php   [mode=%s match=%s]", $mode, $match_mode));
out(sprintf("   element=%s thesaurus=%s soft-deleted=%s", $element_code, $thesaurus, $exclude_deleted ? 'EXCLUDED' : 'migrated'));
out("=====================================================================");

# ----------------------------------------------------------------------
# Bootstrap CollectiveAccess
# ----------------------------------------------------------------------
$setup = CA_BASE_DIR . '/setup.php';
if (!is_readable($setup)) { abort("setup.php not readable: $setup"); }
require_once($setup);

# ----------------------------------------------------------------------
# 0. GUARD RAIL — refuse to run unless the configured DB matches the one named in --database
# ----------------------------------------------------------------------
if (!defined('__CA_DB_DATABASE__')) { abort("__CA_DB_DATABASE__ is not defined."); }
if (__CA_DB_DATABASE__ !== EXPECTED_DB) {
	abort("configured database is '" . __CA_DB_DATABASE__ . "', expected '" . EXPECTED_DB . "'. Refusing to run (production protection).");
}
out("[guard] database = " . __CA_DB_DATABASE__ . " (OK)");

require_once(__CA_MODELS_DIR__ . '/ca_metadata_elements.php');

$db = new Db();

# ----------------------------------------------------------------------
# Resolve element_id + list_id + container position from element_code
# ----------------------------------------------------------------------
$qr = $db->query("SELECT element_id, element_code, datatype, list_id, parent_id, settings FROM ca_metadata_elements WHERE element_code = ?", [$element_code]);
if (!$qr->nextRow()) { abort("element_code '$element_code' not found in ca_metadata_elements."); }
$element_id       = (int)$qr->get('element_id');
$cur_code         = (string)$qr->get('element_code');
$cur_datatype     = (int)$qr->get('datatype');
$cur_list_id      = $qr->get('list_id');
$cur_parent_id    = $qr->get('parent_id');
$cur_settings     = $qr->get('settings');              // raw base64(serialize(...)) blob
$cur_settings_b64 = base64_encode((string)$cur_settings);
$is_sub_element   = ($cur_parent_id !== null && (int)$cur_parent_id > 0);

out(sprintf("[element] id=%d code=%s datatype=%d list_id=%s parent_id=%s%s",
	$element_id, $cur_code, $cur_datatype,
	($cur_list_id === null ? 'NULL' : $cur_list_id),
	($cur_parent_id === null ? 'NULL' : $cur_parent_id),
	$is_sub_element ? '  [CONTAINER SUB-ELEMENT]' : ''));
if ($is_sub_element) {
	out("[element] NOTE: container sub-element — ca_attributes.element_id holds the PARENT id,");
	out("[element]       so every statement filters on ca_attribute_values.element_id (DEFECT 1).");
	out("[element]       Its values are rewritten by scoped SQL, never through the model path,");
	out("[element]       which would blank the sibling sub-elements of the same attribute.");
}
if ($cur_datatype === IS_DATATYPE) {
	out("[element] NOTE: datatype is already " . IS_DATATYPE . " (InformationService) — element conversion step will be a no-op.");
}

# ----------------------------------------------------------------------
# 1. BACKUP (always, even in check/dry-run) — named by element_id, never overwrite
# ----------------------------------------------------------------------
if (!is_dir(SCRATCHPAD)) {
	if (!@mkdir(SCRATCHPAD, 0775, true) && !is_dir(SCRATCHPAD)) {
		abort("cannot create scratchpad: " . SCRATCHPAD);
	}
}
out("");
out("[backup] scratchpad = " . SCRATCHPAD);

$db_name = escapeshellarg(EXPECTED_DB);
$db_pass = defined('__CA_DB_PASSWORD__') ? __CA_DB_PASSWORD__ : '';
$db_host = defined('__CA_DB_HOST__') ? __CA_DB_HOST__ : 'localhost';
$cred = '-u' . escapeshellarg(defined('__CA_DB_USER__') ? __CA_DB_USER__ : 'root');
if ($db_pass !== '') { $cred .= ' -p' . escapeshellarg($db_pass); }
$cred .= ' -h' . escapeshellarg($db_host);

$dump_table = function (string $table, string $suffix, string $where) use ($cred, $db_name, $element_id): void {
	$f = SCRATCHPAD . '/backup_' . $suffix . '_' . $element_id . '.sql';
	if (is_file($f)) {
		out(sprintf("[backup] %-22s -> %s (backup existant conservé)", $suffix, $f));
		return;
	}
	$errf = SCRATCHPAD . '/backup_' . $suffix . '_' . $element_id . '.err';
	$cmd = sprintf(
		'mysqldump --single-transaction %s %s %s --where=%s --no-create-info --complete-insert --skip-extended-insert 2>%s > %s',
		$cred, $db_name, escapeshellarg($table),
		escapeshellarg($where),
		escapeshellarg($errf), escapeshellarg($f)
	);
	$o = []; $rc = 0;
	exec($cmd, $o, $rc);
	// ca_metadata_elements must produce a non-empty dump (the element row exists);
	// value tables may legitimately be empty (e.g. element with 0 values).
	$must_be_nonempty = ($table === 'ca_metadata_elements');
	if ($rc !== 0 || !is_file($f) || ($must_be_nonempty && filesize($f) === 0)) {
		err("[backup] stderr: " . @file_get_contents($errf));
		abort("backup of $table failed (rc=$rc) — refusing to continue.");
	}
	out(sprintf("[backup] %-22s -> %s", $suffix, $f));
};

// (a) the element row  (b) ca_attributes  (c) ca_attribute_values.
// (b) is selected through the value rows: for a container sub-element,
// ca_attributes.element_id is the PARENT and would dump nothing useful.
$dump_table('ca_metadata_elements', 'ca_metadata_elements', 'element_id = ' . $element_id);
$dump_table('ca_attributes',        'ca_attributes',        mig_dump_where_attributes($element_id));
$dump_table('ca_attribute_values',  'ca_attribute_values',  mig_dump_where_attribute_values($element_id));

// (d) rollback SQL: restore original datatype, list_id and settings blob (verbatim).
$settings_hex = bin2hex((string)$cur_settings);
$f_rollback = SCRATCHPAD . '/rollback_element_' . $element_id . '.sql';
if (is_file($f_rollback)) {
	out("[backup] rollback SQL           -> " . $f_rollback . " (backup existant conservé)");
} else {
	$rollback_sql =
		"-- Rollback of the '" . $cur_code . "' (element_id=" . $element_id . ") datatype conversion.\n" .
		"-- Restores datatype=" . $cur_datatype . ", list_id=" . ($cur_list_id === null ? 'NULL' : (int)$cur_list_id) . " and the original settings blob.\n" .
		"-- Run against DATABASE " . EXPECTED_DB . " ONLY. After running, flush caches / restart PHP and reindex.\n" .
		"UPDATE ca_metadata_elements SET\n" .
		"    datatype = " . $cur_datatype . ",\n" .
		"    list_id  = " . ($cur_list_id === null ? 'NULL' : (int)$cur_list_id) . ",\n" .
		"    settings = " . ($settings_hex === '' ? "''" : "UNHEX('" . $settings_hex . "')") . "\n" .
		"WHERE element_id = " . $element_id . ";\n" .
		"-- NOTE: the value payloads (ca_attribute_values) are NOT restored by this file.\n" .
		"-- Use the --backup <file> restore script (one UPDATE per touched row), or re-import\n" .
		"--   backup_ca_attribute_values_" . $element_id . ".sql  (after deleting the migrated rows for element_id=" . $element_id . ")\n";
	file_put_contents($f_rollback, $rollback_sql);
	out("[backup] rollback SQL           -> " . $f_rollback);
}
out("[backup] original settings (base64) = " . $cur_settings_b64);

# ----------------------------------------------------------------------
# 2. BUILD MAPPING (before any modification)
# ----------------------------------------------------------------------
out("");
out("[map] loading store: " . $store_path);
if (!is_readable($store_path)) { abort("$thesaurus.json store not readable: " . $store_path); }
$store = json_decode((string)file_get_contents($store_path), true);
if (!is_array($store) || !isset($store['concepts']) || !is_array($store['concepts'])) {
	abort("$thesaurus.json store malformed (no 'concepts').");
}

// index concepts by `id` (for idno mode) and by normalized label (for label mode).
$byId    = [];   // concept id           => concept
$byLabel = [];   // normalized label     => ['label'=>canonical prefLabel, 'uri'=>uri]
foreach ($store['concepts'] as $uri => $c) {
	if (!is_array($c)) { continue; }
	if (isset($c['id'])) { $byId[(string)$c['id']] = $c; }
	$pref = (string)($c['prefLabel'] ?? '');
	$curi = (string)($c['uri'] ?? $uri);
	$np = mig_normalize($pref);
	// First writer wins so a concept's own prefLabel is never shadowed by another's altLabel.
	if ($np !== '' && !isset($byLabel[$np])) {
		$byLabel[$np] = ['label' => $pref, 'uri' => $curi];
	}
	foreach (($c['altLabels'] ?? []) as $alt) {
		$na = mig_normalize((string)$alt);
		if ($na !== '' && !isset($byLabel[$na])) {
			$byLabel[$na] = ['label' => $pref, 'uri' => $curi];
		}
	}
}
out(sprintf("[map] concepts in store: %d (indexed by id: %d, by normalized label: %d)", count($store['concepts']), count($byId), count($byLabel)));

// preferred locale for list-item labels (fallback labels must be human-readable).
$preferred_locale_id = 0;
if (defined('__CA_DEFAULT_LOCALE__')) {
	try {
		$lqr = $db->query("SELECT locale_id FROM ca_locales WHERE CONCAT(language, '_', country) = ? LIMIT 1", [(string)__CA_DEFAULT_LOCALE__]);
		if ($lqr && $lqr->nextRow()) { $preferred_locale_id = (int)$lqr->get('locale_id'); }
	} catch (Exception $e) {
		// no preferred locale: mig_sql_item_label() then simply takes the lowest locale_id
	}
}
out(sprintf("[map] preferred locale_id for fallback labels = %d (%s)", $preferred_locale_id, defined('__CA_DEFAULT_LOCALE__') ? __CA_DEFAULT_LOCALE__ : '?'));

// distinct item_ids actually used by this element's values (non-null only), ALL TABLES.
// LEFT JOIN: a value pointing at a vanished ca_list_items row must still appear.
$qr = $db->query(mig_sql_distinct_items(), [$element_id]);

$mapping      = [];   // item_id => ['label'=>, 'uri'=>, 'kind'=>'opentheso'|'local', 'idno'=>, 'local_label'=>]
$opentheso_n  = 0;
$local        = [];   // free-text (non-matched) items
$unlabelled   = [];   // items for which NO usable label could be derived — blocks --apply

while ($qr->nextRow()) {
	$item_id = (int)$qr->get('item_id');
	$idno    = (string)$qr->get('idno');

	// fetch the preferred list label (needed for label mode AND for the free-text fallback),
	// best locale first.
	$lqr = $db->query(mig_sql_item_label(), [$item_id, $preferred_locale_id]);
	$raw_label = '';
	if ($lqr->nextRow()) {
		$raw_label = (string)$lqr->get('name_singular');
		if (trim($raw_label) === '') { $raw_label = (string)$lqr->get('name_plural'); }
	}
	$decoded_label = mig_decode($raw_label);   // human-readable, no &amp;

	$hit = null;   // ['label'=>canonical, 'uri'=>...]
	if ($match_mode === 'idno') {
		if ($idno !== '' && isset($byId[$idno])) {
			$c = $byId[$idno];
			$hit = ['label' => (string)($c['prefLabel'] ?? ''), 'uri' => (string)($c['uri'] ?? '')];
		}
	} else { // label
		$nlabel = mig_normalize($raw_label);
		if ($nlabel !== '' && isset($byLabel[$nlabel])) {
			$hit = $byLabel[$nlabel];
		}
	}

	if ($hit !== null && (string)$hit['label'] !== '') {
		$mapping[$item_id] = [
			'label'       => (string)$hit['label'],   // canonical Opentheso prefLabel
			'uri'         => (string)$hit['uri'],
			'kind'        => 'opentheso',
			'idno'        => $idno,
			'local_label' => $decoded_label,
		];
		$opentheso_n++;
		continue;
	}

	// FREE TEXT FALLBACK — the label, NEVER the numeric item_id (DEFECT 2).
	$fallback = mig_fallback_label($raw_label, $idno);
	$entry = [
		'label'       => $fallback,
		'uri'         => '',
		'kind'        => 'local',
		'idno'        => $idno,
		'local_label' => $decoded_label,
	];
	$mapping[$item_id] = $entry;
	$local[] = ['item_id' => $item_id] + $entry;
	if ($fallback === '') {
		$unlabelled[] = $item_id;
	}
}

$n_items = count($mapping);
out(sprintf("[map] distinct item_ids used = %d", $n_items));
out(sprintf("[map]   -> Opentheso-matched = %d (%.1f%%)", $opentheso_n, $n_items > 0 ? (100.0 * $opentheso_n / $n_items) : 0.0));
out(sprintf("[map]   -> free-text (local) = %d", count($local)));

if (count($local) > 0) {
	out("[map] free-text (non-matched) items (stored as 'label||', no URI):");
	foreach ($local as $l) {
		out(sprintf("        item_id=%-6d idno=%-40s label=%s", $l['item_id'], $l['idno'], $l['label'] === '' ? '(AUCUN LIBELLÉ)' : $l['label']));
	}
}
if (count($unlabelled) > 0) {
	out(sprintf("[map] ANOMALY: %d item(s) with no usable label at all (no preferred ca_list_item_labels row, no textual idno):", count($unlabelled)));
	out("        " . implode(', ', array_map('strval', $unlabelled)));
	out("        These would be written as an EMPTY free-text value; the numeric item_id is never an acceptable label.");
}

# ----------------------------------------------------------------------
# 3. SCAN — every value row of the element, with its owning record
#     (records AND value rows are both counted on av.element_id, so the two
#      figures can no longer contradict each other)
# ----------------------------------------------------------------------
$qr = $db->query(mig_sql_scan_values(), [$element_id]);

$rows_by_record    = [];   // "tn/rid" => list of value rows
$all_rows          = [];   // value_id => row (for the restore file)
$workload_by_table = [];
while ($qr->nextRow()) {
	$tn  = (int)$qr->get('table_num');
	$rid = (int)$qr->get('row_id');
	$row = [
		'table_num'       => $tn,
		'row_id'          => $rid,
		'attribute_id'    => (int)$qr->get('attribute_id'),
		'value_id'        => (int)$qr->get('value_id'),
		'item_id'         => (int)$qr->get('item_id'),
		'value_longtext1' => $qr->get('value_longtext1'),
		'value_longtext2' => $qr->get('value_longtext2'),
		'value_decimal1'  => $qr->get('value_decimal1'),
	];
	$rows_by_record[$tn . '/' . $rid][] = $row;
	$all_rows[$row['value_id']] = $row;
}
foreach ($rows_by_record as $k => $rows) {
	$tn = (int)substr($k, 0, (int)strpos($k, '/'));
	$workload_by_table[$tn] = ($workload_by_table[$tn] ?? 0) + 1;
}

$n_records = count($rows_by_record);
$n_values  = count($all_rows);

$qr = $db->query(mig_sql_count_values(true), [$element_id]);
$qr->nextRow();
$n_values_null = (int)$qr->get('n');

// Cross-check: the SQL counters and the PHP-side scan must agree, and both are
// computed on av.element_id. A disagreement here is the DEFECT 1 signature.
$qr = $db->query(mig_sql_count_values(false), [$element_id]);
$qr->nextRow();
$n_values_sql = (int)$qr->get('n');
$qr = $db->query(mig_sql_workload_records(), [$element_id]);
$n_records_sql = 0;
while ($qr->nextRow()) { $n_records_sql++; }
if ($n_values_sql !== $n_values || $n_records_sql !== $n_records) {
	abort(sprintf("counter mismatch (scan %d values / %d records vs SQL %d values / %d records) — refusing to continue.",
		$n_values, $n_records, $n_values_sql, $n_records_sql));
}

out("");
out("=====================================================================");
out(" WORKLOAD (all counters computed on ca_attribute_values.element_id)");
out("=====================================================================");
out(sprintf("[workload] value rows with item_id NOT NULL = %d", $n_values));
out(sprintf("[workload] records carrying them            = %d", $n_records));
out(sprintf("[workload] value rows with item_id NULL (already migrated or empty) = %d", $n_values_null));
foreach ($workload_by_table as $tn => $cnt) {
	$tname = Datamodel::getTableName($tn);
	out(sprintf("[workload]   table_num=%d (%s): %d record(s)", $tn, ($tname !== null ? $tname : '?'), $cnt));
}
if ($n_records === 0) {
	out("[workload] nothing to migrate — item_id is NULL on every value (already migrated or element has 0 values).");
}
$n_objects = $workload_by_table[OBJECTS_TABLE_NUM] ?? 0;

# ----------------------------------------------------------------------
# 3b. Classify the records: live / soft-deleted / dangling
#     (bulk queries per table — no per-record model load)
# ----------------------------------------------------------------------
$record_state = [];   // "tn/rid" => 'live' | 'deleted' | 'dangling'
foreach ($workload_by_table as $tn => $cnt) {
	$t_row = Datamodel::getInstanceByTableNum($tn);
	if (!$t_row) {
		abort("no model class for table_num=$tn — refusing to continue.");
	}
	$tname = $t_row->tableName();
	$pk    = $t_row->primaryKey();
	$has_deleted = (bool)$t_row->hasField('deleted');

	$ids = [];
	foreach ($rows_by_record as $k => $rows) {
		if ($rows[0]['table_num'] === $tn) { $ids[] = $rows[0]['row_id']; }
	}
	$existing = [];
	$deleted  = [];
	foreach (array_chunk($ids, 500) as $chunk) {
		$ph = implode(',', array_fill(0, count($chunk), '?'));
		$sel = $has_deleted ? "$pk, deleted" : "$pk, 0 AS deleted";
		$rqr = $db->query("SELECT $sel FROM $tname WHERE $pk IN ($ph)", $chunk);
		while ($rqr->nextRow()) {
			$rid = (int)$rqr->get($pk);
			$existing[$rid] = true;
			if ((int)$rqr->get('deleted') === 1) { $deleted[$rid] = true; }
		}
	}
	foreach ($ids as $rid) {
		$k = $tn . '/' . $rid;
		if (!isset($existing[$rid]))      { $record_state[$k] = 'dangling'; }
		elseif (isset($deleted[$rid]))    { $record_state[$k] = 'deleted'; }
		else                              { $record_state[$k] = 'live'; }
	}
}

$n_live = $n_deleted = $n_dangling = 0;
$v_live = $v_deleted = $v_dangling = 0;
foreach ($rows_by_record as $k => $rows) {
	switch ($record_state[$k] ?? 'live') {
		case 'deleted':  $n_deleted++;  $v_deleted  += count($rows); break;
		case 'dangling': $n_dangling++; $v_dangling += count($rows); break;
		default:         $n_live++;     $v_live     += count($rows); break;
	}
}
out(sprintf("[workload] live records      = %-7d (%d value rows)", $n_live, $v_live));
out(sprintf("[workload] soft-deleted      = %-7d (%d value rows) -> %s",
	$n_deleted, $v_deleted, $exclude_deleted ? 'EXCLUDED by --exclude-deleted' : 'MIGRATED (scoped SQL)'));
out(sprintf("[workload] dangling row_id   = %-7d (%d value rows) -> MIGRATED (scoped SQL; the record no longer exists)",
	$n_dangling, $v_dangling));

# ----------------------------------------------------------------------
# 4. CHECK — full simulation, zero write
# ----------------------------------------------------------------------
$plan            = [];   // value_id => ['label'=>, 'uri'=>, 'path'=>'model'|'sql', 'record'=>k]
$predicted_hybrid  = 0;  // rows that would keep item_id
$predicted_orphan  = 0;  // rows that would keep a numeric value_longtext1
$no_mapping        = [];
$dup_attr_rows     = 0;  // >1 value row of this element under one attribute -> SQL path

foreach ($rows_by_record as $k => $rows) {
	$state = $record_state[$k] ?? 'live';
	$by_attr = [];
	foreach ($rows as $r) { $by_attr[$r['attribute_id']][] = $r; }

	foreach ($rows as $r) {
		$iid = $r['item_id'];
		if (!isset($mapping[$iid])) {
			$no_mapping[$iid] = ($no_mapping[$iid] ?? 0) + 1;
			$predicted_hybrid++;                       // would be left untouched, item_id kept
			continue;
		}
		if (!mig_should_migrate_deleted($state === 'deleted', $exclude_deleted)) {
			continue;                                   // deliberately skipped and announced
		}
		$m     = $mapping[$iid];
		$label = (string)$m['label'];
		if ($label === '') {
			$predicted_orphan++;                        // empty label is not acceptable either
		}
		// The model path is reserved for a top-level element on a live record carrying a
		// single value of this element under the attribute. Every other case is rewritten
		// by scoped SQL, which cannot silently fail and cannot blank a container sibling.
		$use_model = (!$is_sub_element)
			&& ($state === 'live')
			&& (count($by_attr[$r['attribute_id']]) === 1);
		if (!$use_model && !$is_sub_element && $state === 'live') { $dup_attr_rows++; }
		$plan[$r['value_id']] = [
			'label'  => $label,
			'uri'    => (string)$m['uri'],
			'path'   => $use_model ? 'model' : 'sql',
			'record' => $k,
			'state'  => $state,
		];
	}
}

$n_planned = count($plan);
$n_model   = 0; $n_sql = 0;
foreach ($plan as $p) { if ($p['path'] === 'model') { $n_model++; } else { $n_sql++; } }

out("");
out("=====================================================================");
out(" CHECK (simulation, nothing written)");
out("=====================================================================");
out(sprintf("[check] value rows to rewrite        = %d  (model path %d / scoped SQL %d)", $n_planned, $n_model, $n_sql));
out(sprintf("[check] value rows deliberately left = %d", $n_values - $n_planned));
if ($exclude_deleted && $v_deleted > 0) {
	out(sprintf("[check]   of which soft-deleted (--exclude-deleted) = %d value row(s) on %d record(s)", $v_deleted, $n_deleted));
}
if ($dup_attr_rows > 0) {
	out(sprintf("[check] %d value row(s) share an attribute with another value of the same element -> scoped SQL (the model path would give them all the same value).", $dup_attr_rows));
}
if (count($no_mapping) > 0) {
	out(sprintf("[check] ANOMALY: %d item_id(s) with no mapping at all (value row would keep its item_id => hybrid):", count($no_mapping)));
	foreach ($no_mapping as $iid => $cnt) { out(sprintf("        item_id=%-8d %d value row(s)", $iid, $cnt)); }
}
if ($predicted_orphan > 0) {
	out(sprintf("[check] ANOMALY: %d value row(s) would be written with an EMPTY label.", $predicted_orphan));
}
out(sprintf("[check] predicted residuals after migration: hybrid=%d orphan=%d (both MUST be 0)", $predicted_hybrid, $predicted_orphan));

out("");
out("[sample] up to 15 example transformations (table/row, old item_id/label -> new IS value):");
$shown = 0;
foreach ($plan as $value_id => $p) {
	if ($shown >= 15) { break; }
	$r = $all_rows[$value_id];
	$iid = $r['item_id'];
	out(sprintf("        %s/%-7d [%-8s %-5s] item_id=%-6d '%s'  ->  '%s'",
		(Datamodel::getTableName($r['table_num']) ?: $r['table_num']), $r['row_id'],
		$p['state'], $p['path'], $iid,
		$mapping[$iid]['local_label'] ?? '(?)',
		mig_build_is_value($p['label'], $p['uri'])));
	$shown++;
}

$check_failed = ($predicted_hybrid > 0 || $predicted_orphan > 0 || count($unlabelled) > 0);

if (!$apply) {
	out("");
	out("=====================================================================");
	out(sprintf(" %s complete. No datatype change, no value writes were performed.", $mode));
	out(" Backups + rollback SQL are in: " . SCRATCHPAD);
	out($check_failed
		? " RESULT: NOT SAFE to --apply — fix the anomalies above first."
		: " RESULT: safe to --apply (0 residual predicted).");
	out("=====================================================================");
	exit($check_failed ? 2 : 0);
}

if ($check_failed) {
	out("");
	abort("--check predicts " . $predicted_hybrid . " hybrid and " . $predicted_orphan . " orphaned row(s) (and "
		. count($unlabelled) . " unlabelled item(s)). Refusing to --apply. Nothing was written.");
}

# ----------------------------------------------------------------------
# 5. RESTORE FILE — written BEFORE the first write
# ----------------------------------------------------------------------
if ($backup_file === '') {
	$backup_file = SCRATCHPAD . '/restore_values_' . $element_id . '.sql';
}
if (is_file($backup_file)) {
	abort("--backup target already exists, refusing to overwrite: " . $backup_file);
}
$fh = @fopen($backup_file, 'w');
if (!$fh) { abort("cannot open --backup file for writing: " . $backup_file); }
fwrite($fh, "-- Restore script for element_id=" . $element_id . " (" . $cur_code . ") on database " . EXPECTED_DB . "\n");
fwrite($fh, "-- Generated " . date('c') . " by migrate_element_to_is.php before --apply.\n");
fwrite($fh, "-- One UPDATE per touched ca_attribute_values row, restoring its pre-migration payload.\n");
fwrite($fh, "START TRANSACTION;\n");
foreach (array_keys($plan) as $value_id) {
	fwrite($fh, mig_backup_statement($all_rows[$value_id]) . "\n");
}
fwrite($fh, "COMMIT;\n");
fclose($fh);
out("");
out(sprintf("[backup] restore script         -> %s (%d row(s))", $backup_file, $n_planned));

# ----------------------------------------------------------------------
# 6. APPLY
# ----------------------------------------------------------------------
out("");
out("=====================================================================");
out(" APPLYING migration (single transaction)");
out("=====================================================================");

require_once(__CA_LIB_DIR__ . '/Db/Transaction.php');
$trans = new Transaction($db);

try {
	# --- 6a. Convert the element definition to InformationService ---
	$t_element = new ca_metadata_elements();
	$t_element->setTransaction($trans);
	if (!$t_element->load($element_id)) { throw new Exception("cannot load ca_metadata_elements " . $element_id); }

	if ((int)$t_element->get('datatype') !== IS_DATATYPE) {
		$t_element->setMode(ACCESS_WRITE);
		$t_element->set('datatype', IS_DATATYPE);
		$t_element->set('list_id', null);
		$t_element->setSetting('service', IS_SERVICE);
		$t_element->setSetting('thesaurus', $thesaurus);
		$t_element->update();
		if ($t_element->numErrors() > 0) {
			throw new Exception("element conversion failed: " . join(' | ', $t_element->getErrors()));
		}
		out("[6a] element " . $element_id . " converted to datatype=" . IS_DATATYPE . " (service=" . IS_SERVICE . ", thesaurus=" . $thesaurus . ")");
	} else {
		$t_element->setMode(ACCESS_WRITE);
		$t_element->setSetting('service', IS_SERVICE);
		$t_element->setSetting('thesaurus', $thesaurus);
		$t_element->update();
		out("[6a] element already datatype=" . IS_DATATYPE . "; ensured service/thesaurus settings.");
	}

	// flush element caches so the new datatype is picked up when reloading rows.
	if (method_exists($t_element, 'flushCacheForElement')) { $t_element->flushCacheForElement(); }
	if (class_exists('MemoryCache')) { @MemoryCache::flush('ElementDataTypes'); @MemoryCache::flush('ElementCodes'); }
	if (class_exists('CompositeCache')) { @CompositeCache::flush('ElementSets'); @CompositeCache::flush('ElementList'); }
	if (class_exists('ca_attributes') && property_exists('ca_attributes', 's_ca_attributes_element_instance_cache')) {
		ca_attributes::$s_ca_attributes_element_instance_cache = [];
		out("[6a] purged ca_attributes::\$s_ca_attributes_element_instance_cache (stale element-instance cache).");
	}

	# --- 6b. Rewrite the values, record by record, following the plan ---
	$trans_db = $trans->getDb();
	$ok = 0; $fail = 0;
	$written_model = 0; $written_sql = 0; $repaired = 0;
	$i = 0;

	$rewrite_sql = function (int $value_id, string $label, string $uri) use ($trans_db): void {
		$trans_db->query(mig_sql_rewrite_value(), [
			str_replace('|', '/', $label),
			str_replace('|', '', $uri),
			$value_id,
		]);
	};

	foreach ($rows_by_record as $k => $rows) {
		$i++;
		$planned_here = [];
		foreach ($rows as $r) {
			if (isset($plan[$r['value_id']])) { $planned_here[$r['value_id']] = $r; }
		}
		if (!$planned_here) { continue; }

		$model_rows = [];
		foreach ($planned_here as $vid => $r) {
			if ($plan[$vid]['path'] === 'model') { $model_rows[$r['attribute_id']] = $r; }
		}

		if ($model_rows) {
			$table_num = $rows[0]['table_num'];
			$row_id    = $rows[0]['row_id'];
			$t_row = Datamodel::getInstanceByTableNum($table_num);
			if (!$t_row) { throw new Exception("no model class for table_num=$table_num (row_id=$row_id) — rolling back."); }
			$t_row->setTransaction($trans);
			if (!$t_row->load($row_id)) {
				throw new Exception($t_row->tableName() . " row $row_id could not be loaded although the scan said it exists — rolling back.");
			}
			foreach ($model_rows as $attribute_id => $r) {
				$p = $plan[$r['value_id']];
				$t_row->editAttribute($attribute_id, $element_code, [$element_code => mig_build_is_value($p['label'], $p['uri'])]);
			}
			$t_row->update();
			if ($t_row->numErrors() > 0) {
				out(sprintf("      %s/%-7d FAIL %s", $t_row->tableName(), $row_id, join(' | ', $t_row->getErrors())));
				$fail++;
				throw new Exception($t_row->tableName() . " row $row_id update failed — rolling back entire migration.");
			}
			$written_model += count($model_rows);
		}

		// scoped SQL for container sub-elements, soft-deleted records, dangling records
		// and duplicate value rows.
		foreach ($planned_here as $vid => $r) {
			if ($plan[$vid]['path'] === 'sql') {
				$rewrite_sql($vid, $plan[$vid]['label'], $plan[$vid]['uri']);
				$written_sql++;
			}
		}
		$ok++;

		if (($i % 200) === 0) {
			out(sprintf("      ...progress %d/%d records (model=%d sql=%d)", $i, $n_records, $written_model, $written_sql));
		}
	}

	out(sprintf("[6b] records processed=%d ; value rows written: model path=%d, scoped SQL=%d.", $ok, $written_model, $written_sql));
	if ($fail > 0) { throw new Exception("$fail record(s) failed — rolling back."); }

	# --- 6c. READ BACK every planned row and repair the ones the model did not write ---
	# This is the fix for the second code path: ca_attributes::editAttribute can skip a
	# value silently, InformationServiceAttributeValue::parseValue can answer
	# `_dont_save`, and BaseModelWithAttributes::editAttribute queues nothing when it
	# believes nothing changed. In all those cases the row keeps the numeric item_id
	# that ListAttributeValue::parseValue had stored in value_longtext1.
	$verified = [];
	$repair_reasons = [];
	$value_ids = array_keys($plan);
	foreach (array_chunk($value_ids, 500) as $chunk) {
		$vqr = $trans_db->query(mig_sql_read_values(count($chunk)), $chunk);
		while ($vqr->nextRow()) {
			$vid = (int)$vqr->get('value_id');
			$row = [
				'item_id'         => $vqr->get('item_id'),
				'value_longtext1' => $vqr->get('value_longtext1'),
				'value_longtext2' => $vqr->get('value_longtext2'),
			];
			$expected = mig_expected_row($plan[$vid]['label'], $plan[$vid]['uri']);
			if (!mig_row_matches_expected($row, $expected)) {
				$reason = mig_row_residual_reason($row);
				$reason = ($reason === '' ? 'mismatch' : $reason);
				$repair_reasons[$reason] = ($repair_reasons[$reason] ?? 0) + 1;
				$rewrite_sql($vid, $plan[$vid]['label'], $plan[$vid]['uri']);
				$repaired++;
			}
			$verified[$vid] = true;
		}
	}
	$missing = array_diff($value_ids, array_keys($verified));
	if ($missing) {
		throw new Exception(count($missing) . " planned value row(s) vanished during the migration (value_id " . implode(',', array_slice($missing, 0, 10)) . "...) — rolling back.");
	}
	out(sprintf("[6c] read-back of %d row(s): %d repaired by scoped SQL (model path had not written them).", count($verified), $repaired));
	foreach ($repair_reasons as $reason => $cnt) {
		out(sprintf("[6c]   %-9s : %d row(s)", $reason, $cnt));
	}

	# --- 6d. Final integrity assertion, INSIDE the transaction (DEFECT 3) ---
	$vqr = $trans_db->query(mig_sql_hybrid_check(), [$element_id]);
	$vqr->nextRow();
	$hybrid_n = (int)$vqr->get('n');

	$vqr = $trans_db->query(mig_sql_orphan_check(), [$element_id]);
	$vqr->nextRow();
	$orphan_n = (int)$vqr->get('n');

	$tolerated_hybrid = $exclude_deleted ? $v_deleted : 0;
	if ($hybrid_n > $tolerated_hybrid || $orphan_n !== 0) {
		throw new Exception(sprintf(
			"integrity assertion FAILED before commit: %d hybrid row(s) (tolerated %d) and %d orphaned row(s) for element_id=%d, ALL TABLES.",
			$hybrid_n, $tolerated_hybrid, $orphan_n, $element_id));
	}
	out(sprintf("[6d] integrity OK inside the transaction: hybrid=%d (tolerated %d) orphan=%d.", $hybrid_n, $tolerated_hybrid, $orphan_n));

	$trans->commit();
	out("[apply] transaction COMMITTED.");

} catch (Exception $e) {
	$trans->rollback();
	err("[apply] transaction ROLLED BACK: " . $e->getMessage());
	abort("migration aborted, database unchanged (rolled back). Cause: " . $e->getMessage());
}

# ----------------------------------------------------------------------
# 7. POST-COMMIT REPORT (read-only)
# ----------------------------------------------------------------------
out("");
out("[verify] element datatype now:");
$qr = $db->query("SELECT datatype, list_id FROM ca_metadata_elements WHERE element_id = ?", [$element_id]);
$qr->nextRow();
out(sprintf("         datatype=%d list_id=%s (expected 20 / NULL)", (int)$qr->get('datatype'), ($qr->get('list_id') === null ? 'NULL' : $qr->get('list_id'))));

out("[verify] up to 5 migrated Opentheso values (longtext1=label, longtext2=uri, item_id should be NULL):");
$qr = $db->query(
	"SELECT av.value_id, av.item_id, av.value_longtext1, av.value_longtext2
	 FROM ca_attribute_values av
	 WHERE av.element_id = ? AND av.value_longtext2 <> '' AND av.value_longtext2 IS NOT NULL
	 LIMIT 5",
	[$element_id]
);
while ($qr->nextRow()) {
	out(sprintf("         value_id=%-8d item_id=%s  label='%s'  uri='%s'",
		(int)$qr->get('value_id'),
		($qr->get('item_id') === null ? 'NULL' : $qr->get('item_id')),
		(string)$qr->get('value_longtext1'),
		(string)$qr->get('value_longtext2')));
}

out("[verify] up to 1 local free-text value (longtext2 empty):");
$qr = $db->query(
	"SELECT av.value_id, av.item_id, av.value_longtext1, av.value_longtext2
	 FROM ca_attribute_values av
	 WHERE av.element_id = ? AND (av.value_longtext2 = '' OR av.value_longtext2 IS NULL)
	   AND av.value_longtext1 <> '' AND av.value_longtext1 IS NOT NULL
	 LIMIT 1",
	[$element_id]
);
while ($qr->nextRow()) {
	out(sprintf("         value_id=%-8d item_id=%s  label='%s'  uri='%s'",
		(int)$qr->get('value_id'),
		($qr->get('item_id') === null ? 'NULL' : $qr->get('item_id')),
		(string)$qr->get('value_longtext1'),
		(string)$qr->get('value_longtext2')));
}

out("");
out(sprintf("[reindex] %d live ca_objects were modified and SHOULD BE REINDEXED (not done by this script).", $n_objects));
out("          Soft-deleted / dangling records migrated via direct SQL do NOT need reindexing.");
out("          Run e.g.: php " . CA_BASE_DIR . "/support/utils/caUtils reindex-search-index -t ca_objects");
out("          If other tables were migrated, reindex them too.");
out("");
out("=====================================================================");
out(sprintf(" APPLY complete. %d value row(s) migrated (%d model, %d SQL, %d repaired).",
	$n_planned, $written_model, $written_sql, $repaired));
out(" Restore script: " . $backup_file);
out("=====================================================================");
exit(0);
