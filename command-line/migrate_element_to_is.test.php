<?php
/**
 * migrate_element_to_is.test.php
 *
 * Headless tests (no CollectiveAccess, no database) for the PURE helpers of
 * migrate_element_to_is.php, extracted into migrate_element_to_is_lib.php.
 *
 * Run:  php migrate_element_to_is.test.php
 *
 * The suite is organised around the three defects fixed in that script:
 *   1. every statement filters on ca_attribute_values.element_id (av.element_id),
 *      never on ca_attributes.element_id;
 *   2. the free-text fallback is the LABEL, formatted "label||" — never the
 *      numeric item_id;
 *   3. soft-deleted records are an explicit include/exclude decision.
 *
 * @package museesDeFrance
 */

if (PHP_SAPI !== 'cli') { exit(1); }

require_once(__DIR__ . '/migrate_element_to_is_lib.php');

$passed = 0; $failed = 0;

function t(string $name, callable $fn): void {
	global $passed, $failed;
	try { $fn(); $passed++; echo "  ok   - $name\n"; }
	catch (Throwable $e) { $failed++; echo "  FAIL - $name\n         " . $e->getMessage() . "\n"; }
}
function eq($expected, $actual, string $msg = ''): void {
	if ($expected !== $actual) {
		throw new Exception(($msg !== '' ? $msg . ' — ' : '')
			. 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
	}
}
function ok($cond, string $msg = ''): void { if (!$cond) { throw new Exception($msg !== '' ? $msg : 'assertion failed'); } }

/**
 * Collapse whitespace so a statement can be matched regardless of indentation.
 */
function flat(string $sql): string { return trim(preg_replace('/\s+/', ' ', $sql)); }

echo "migrate_element_to_is — pure helpers\n";

# ----------------------------------------------------------------------
echo "\nDEFECT 1 — every statement filters on av.element_id\n";
# ----------------------------------------------------------------------

$element_statements = [
	'mig_sql_scan_values'      => mig_sql_scan_values(),
	'mig_sql_workload_records' => mig_sql_workload_records(),
	'mig_sql_count_values(0)'  => mig_sql_count_values(false),
	'mig_sql_count_values(1)'  => mig_sql_count_values(true),
	'mig_sql_distinct_items'   => mig_sql_distinct_items(),
	'mig_sql_hybrid_check'     => mig_sql_hybrid_check(),
	'mig_sql_orphan_check'     => mig_sql_orphan_check(),
];

foreach ($element_statements as $name => $sql) {
	t("$name filters on av.element_id", function () use ($sql) {
		ok(strpos(flat($sql), 'av.element_id = ?') !== false, 'no "av.element_id = ?" filter in: ' . flat($sql));
	});
	t("$name never filters on a.element_id", function () use ($sql) {
		ok(!preg_match('/\ba\.element_id\b/', $sql), 'found a.element_id (container parent!) in: ' . flat($sql));
	});
}

t('the workload query joins FROM ca_attribute_values, not FROM ca_attributes', function () {
	$sql = flat(mig_sql_workload_records());
	ok(preg_match('/FROM ca_attribute_values av/i', $sql), 'workload must be driven by the value rows');
	ok(preg_match('/JOIN ca_attributes a ON a\.attribute_id = av\.attribute_id/i', $sql), 'join on attribute_id expected');
});

t('records and value rows are counted on the SAME column', function () {
	ok(strpos(flat(mig_sql_workload_records()), 'av.element_id = ?') !== false);
	ok(strpos(flat(mig_sql_count_values(false)), 'av.element_id = ?') !== false);
});

t('the rewrite statement is scoped to one value_id', function () {
	$sql = flat(mig_sql_rewrite_value());
	ok(strpos($sql, 'WHERE value_id = ?') !== false, 'rewrite must be scoped by value_id');
	ok(strpos($sql, 'item_id = NULL') !== false, 'rewrite must clear item_id');
	ok(strpos($sql, 'value_decimal1 = NULL') !== false, 'rewrite must clear the List decimal payload');
});

t('the read-back statement has one placeholder per value_id', function () {
	eq(3, substr_count(mig_sql_read_values(3), '?'));
	eq(1, substr_count(mig_sql_read_values(0), '?'), 'degenerate size must still be a valid statement');
});

t('the ca_attributes backup selects through the value rows, not element_id', function () {
	$w = mig_dump_where_attributes(269);
	ok(strpos($w, 'attribute_id IN (SELECT attribute_id FROM ca_attribute_values WHERE element_id = 269)') !== false, $w);
	ok(!preg_match('/^element_id/', $w), 'a plain element_id filter dumps nothing for a container sub-element');
});

t('the ca_attribute_values backup filters on element_id', function () {
	eq('element_id = 176', mig_dump_where_attribute_values(176));
});

t('backup WHERE clauses are integer-safe', function () {
	// the signature is int-typed, so nothing but digits can reach the clause
	eq('element_id = 269', mig_dump_where_attribute_values((int)'269; DROP TABLE ca_attributes'));
	eq('attribute_id IN (SELECT attribute_id FROM ca_attribute_values WHERE element_id = 0)',
		mig_dump_where_attributes((int)'oops'));
});

# ----------------------------------------------------------------------
echo "\nDEFECT 2 — free text is \"label||URI\", never the item_id\n";
# ----------------------------------------------------------------------

t('a matched concept is stored as label||uri', function () {
	eq('histoire||https://opentheso/th294/123', mig_build_is_value('histoire', 'https://opentheso/th294/123'));
});

t('free text is stored as label|| with an empty URI', function () {
	eq('histoire||', mig_build_is_value('histoire', ''));
});

t('the encoding always has exactly three segments', function () {
	foreach ([['a', ''], ['a|b', 'u|v'], ['', ''], ['é | œ', 'http://x']] as [$l, $u]) {
		eq(3, count(explode('|', mig_build_is_value($l, $u))), "label='$l' uri='$u'");
	}
});

t('a pipe in the label would break the encoding and is replaced by /', function () {
	eq('peinture / huile||', mig_build_is_value('peinture | huile', ''));
});

t('fallback uses the preferred list-item label', function () {
	eq('histoire', mig_fallback_label('histoire', 'DMF_LEX_11226'));
});

t('fallback decodes HTML entities and trims', function () {
	eq("arts & traditions", mig_fallback_label('  arts &amp; traditions ', null));
});

t('fallback falls back to a textual idno when there is no label', function () {
	eq('DMF_LEX_11226', mig_fallback_label(null, 'DMF_LEX_11226'));
	eq('DMF_LEX_11226', mig_fallback_label('   ', 'DMF_LEX_11226'));
});

t('fallback NEVER returns a numeric item_id, whatever the inputs', function () {
	// the exact regression: 126 rows written as "11226" instead of "histoire"
	eq('', mig_fallback_label('11226', '11226'));
	eq('', mig_fallback_label(null, '11224'));
	eq('', mig_fallback_label('', null));
	eq('', mig_fallback_label('11095', null));
});

t('an empty fallback is detectable so the caller can block --apply', function () {
	ok(mig_fallback_label(null, null) === '', 'must be empty, not "0" and not the item_id');
});

t('a numeric residual is recognised', function () {
	ok(mig_is_numeric_residual('11226'));
	ok(mig_is_numeric_residual(11226));
	ok(!mig_is_numeric_residual('histoire'));
	ok(!mig_is_numeric_residual('11226 bis'));
	ok(!mig_is_numeric_residual(''));
	ok(!mig_is_numeric_residual(null));
});

t('expected row state clears item_id and keeps label/uri', function () {
	eq(['value_longtext1' => 'histoire', 'value_longtext2' => 'http://x', 'item_id' => null],
		mig_expected_row('histoire', 'http://x'));
});

t('read-back accepts a correctly migrated row', function () {
	$exp = mig_expected_row('histoire', 'http://x');
	ok(mig_row_matches_expected(['item_id' => null, 'value_longtext1' => 'histoire', 'value_longtext2' => 'http://x'], $exp));
});

t('read-back rejects the row the model path did not write', function () {
	$exp = mig_expected_row('histoire', 'http://x');
	// still a List payload: longtext1 = (int)item_id, as written by ListAttributeValue::parseValue()
	ok(!mig_row_matches_expected(['item_id' => 11226, 'value_longtext1' => '11226', 'value_longtext2' => ''], $exp));
	// item_id reset by the old step 4c but text never rewritten -> the orphan we observed
	ok(!mig_row_matches_expected(['item_id' => null, 'value_longtext1' => '11226', 'value_longtext2' => ''], $exp));
});

t('residual rows are classified hybrid / orphan / clean', function () {
	eq('hybrid', mig_row_residual_reason(['item_id' => 11226, 'value_longtext1' => '11226']));
	eq('orphan', mig_row_residual_reason(['item_id' => null, 'value_longtext1' => '11226']));
	eq('',       mig_row_residual_reason(['item_id' => null, 'value_longtext1' => 'histoire']));
	eq('',       mig_row_residual_reason(['item_id' => null, 'value_longtext1' => '']));
});

t('normalization is accent- and case-insensitive (unchanged behaviour)', function () {
	eq('ethnologie', mig_normalize('Ethnologie'));
	eq('arts & traditions', mig_normalize(' Arts &amp;  Traditions '));
	eq("oeuvre d'art", mig_normalize('Œuvre d’art'));
});

# ----------------------------------------------------------------------
echo "\nDEFECT 2b — soft-deleted records are an explicit decision\n";
# ----------------------------------------------------------------------

t('a live record is always migrated', function () {
	ok(mig_should_migrate_deleted(false, false));
	ok(mig_should_migrate_deleted(false, true));
});

t('a soft-deleted record is migrated by default', function () {
	ok(mig_should_migrate_deleted(true, false), 'an orphan value on a deleted record is still a value');
});

t('--exclude-deleted opts out, and only then', function () {
	ok(!mig_should_migrate_deleted(true, true));
});

# ----------------------------------------------------------------------
echo "\nRestore file\n";
# ----------------------------------------------------------------------

t('a restore statement puts the pre-migration payload back', function () {
	eq("UPDATE ca_attribute_values SET value_longtext1 = '11226', value_longtext2 = NULL, value_decimal1 = NULL, item_id = 11226 WHERE value_id = 42;",
		mig_backup_statement([
			'value_id' => 42, 'item_id' => 11226,
			'value_longtext1' => '11226', 'value_longtext2' => null, 'value_decimal1' => null,
		]));
});

t('a restore statement escapes quotes and backslashes', function () {
	$s = mig_backup_statement([
		'value_id' => 7, 'item_id' => null,
		'value_longtext1' => "l'été \\ x", 'value_longtext2' => '', 'value_decimal1' => null,
	]);
	ok(strpos($s, "'l\\'été \\\\ x'") !== false, $s);
	ok(strpos($s, 'item_id = NULL') !== false, $s);
	ok(strpos($s, "value_longtext2 = ''") !== false, $s);
});

# ----------------------------------------------------------------------
echo "\n" . str_repeat('-', 60) . "\n";
printf("%d passed, %d failed\n", $passed, $failed);
exit($failed > 0 ? 1 : 0);
