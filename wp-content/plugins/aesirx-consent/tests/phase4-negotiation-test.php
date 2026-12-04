<?php
// SPDX-License-Identifier: GPL-3.0-only
// Standalone PHP CLI conformance test for Phase 4 ePD 5(3) / IEEE 7012 / GPC bridge.
// Run with: php wp-content/plugins/aesirx-consent/tests/phase4-negotiation-test.php

define('AESIRX_PHASE4_TEST_MODE', true);
require_once __DIR__ . '/../includes/phase4-negotiation.php';

function assert_eq($actual, $expected, string $msg): void {
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL: {$msg} (expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . ")\n");
        exit(1);
    }
}

$origin = 'https://wp-demo.example';

// 1. Disabled by default
$disabled = aesirx_phase4_evaluate_negotiation(array(), $origin, array(), true);
assert_eq($disabled['ok'], false, 'Phase 4 must be inert by default');
assert_eq($disabled['code'], 'phase4_negotiation_disabled', 'Disabled error code');

// 2. Enabled: manifest hash validation & mismatch fails closed
$opts = array('phase4_negotiation_enabled' => true, 'controller_name' => 'WP Demo ApS');
$manifest = aesirx_phase4_build_manifest($opts, $origin);
assert_eq($manifest['websiteIdSlot']['status'], 'parked_pending_concordium_spec', 'Website ID slot parked');

$mismatch = aesirx_phase4_evaluate_negotiation($opts, $origin, array('expectedDisclosureHash' => 'stale'), false);
assert_eq($mismatch['ok'], false, 'Stale disclosureHash must fail closed');
assert_eq($mismatch['code'], 'disclosure_hash_mismatch', 'Hash mismatch code');

// 3. Reject-all with Sec-GPC: 1
$rej = aesirx_phase4_evaluate_negotiation($opts, $origin, array(
    'expectedDisclosureHash' => $manifest['disclosureHash'],
    'defaultAction' => 'reject-all',
), true);
assert_eq($rej['ok'], true, 'Reject-all succeeds');
assert_eq($rej['outcome'], 'auto-reject', 'Outcome auto-reject');
assert_eq($rej['gpcActive'], true, 'GPC flag recorded');
assert_eq($rej['allowedPurposes'], array('strictly-necessary'), 'Only strictly necessary allowed');

// 4. IEEE 7012 FIRST-PARTY-ONLY match
$ok = aesirx_phase4_evaluate_negotiation($opts, $origin, array(
    'expectedDisclosureHash' => $manifest['disclosureHash'],
    'defaultAction' => 'negotiate-within-bounds',
    'ieee7012AcceptedTerms' => array('IEEE-7012:FIRST-PARTY-ONLY'),
), false);
assert_eq($ok['outcome'], 'bounded-auto-accept', 'IEEE 7012 match bounded-auto-accept');

// 5. Unmatched offer escalates to human
$esc = aesirx_phase4_evaluate_negotiation($opts, $origin, array(
    'expectedDisclosureHash' => $manifest['disclosureHash'],
    'defaultAction' => 'negotiate-within-bounds',
    'ieee7012AcceptedTerms' => array(),
), false);
assert_eq($esc['outcome'], 'escalate-to-human', 'Unmatched escalates to human');
assert_eq($esc['requiresHumanApproval'], true, 'Requires human approval');

echo "WordPress Phase 4 ePD 5(3) / IEEE 7012 / GPC bridge checks passed OK\n";
