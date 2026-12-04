<?php
// SPDX-License-Identifier: GPL-3.0-only
// Phase 4 (AX-4C) — Opt-in ePrivacy Art. 5(3) Disclosure Manifest, IEEE 7012 & GPC/CCPA
// Agentic Consent Negotiation REST Bridge for AesirX WordPress Consent Plugin.
// Completely inert unless `phase4_negotiation_enabled` is explicitly enabled in options.

if (!defined('ABSPATH') && !defined('AESIRX_PHASE4_TEST_MODE')) {
    exit;
}

function aesirx_phase4_default_options(): array {
    return array(
        'phase4_negotiation_enabled' => false,
        'controller_name' => '',
        'controller_contact' => '',
        'policy_version' => '2026-12-v1',
        'policy_url' => '',
        'supported_ieee7012_terms' => array('IEEE-7012:SD-BASE', 'IEEE-7012:FIRST-PARTY-ONLY'),
    );
}

function aesirx_phase4_compute_disclosure_hash(array $manifest): string {
    $copy = $manifest;
    unset($copy['disclosureHash']);
    ksort($copy);
    return hash('sha256', 'epd53-wp-v1:' . json_encode($copy));
}

function aesirx_phase4_build_manifest(array $options, string $origin): array {
    $opts = array_merge(aesirx_phase4_default_options(), $options);
    $manifest = array(
        'schemaVersion' => '4.0.0',
        'controllerName' => $opts['controller_name'] !== '' ? $opts['controller_name'] : 'WordPress Site Controller',
        'controllerOrigin' => $origin,
        'controllerContact' => $opts['controller_contact'] !== '' ? $opts['controller_contact'] : 'privacy@example.com',
        'policyVersion' => $opts['policy_version'],
        'policyUrl' => $opts['policy_url'] !== '' ? $opts['policy_url'] : rtrim($origin, '/') . '/privacy-policy',
        'supportedRegimes' => array('eu-opt-in', 'us-opt-out'),
        'supportedIeee7012Terms' => $opts['supported_ieee7012_terms'],
        'websiteIdSlot' => array(
            'status' => 'parked_pending_concordium_spec',
            'note' => 'Reserved for official Concordium Website ID integration',
        ),
        'purposes' => array(
            array(
                'id' => 'strictly-necessary',
                'legalBasis' => 'strictly-necessary',
                'description' => 'Session security and consent receipt storage strictly necessary for site delivery.',
                'dataCollected' => array('session-csrf-token', 'consent-receipt-id'),
                'terminalStorageItems' => array(
                    array('name' => 'aesirx_consent_receipt', 'kind' => 'cookie', 'durationSeconds' => 3600, 'strictlyNecessary' => true),
                ),
                'namedRecipients' => array(),
                'retentionDays' => 1,
            ),
            array(
                'id' => 'first-party-analytics',
                'legalBasis' => 'consent',
                'description' => 'Aggregated first-party WordPress analytics hosted locally with zero third-party sharing.',
                'dataCollected' => array('page-path'),
                'terminalStorageItems' => array(
                    array('name' => 'aesirx_fp_analytics', 'kind' => 'localStorage', 'durationSeconds' => 2592000, 'strictlyNecessary' => false),
                ),
                'namedRecipients' => array(),
                'retentionDays' => 30,
                'involvesSaleOrSharing' => false,
                'involvesCrossSiteTracking' => false,
            ),
        ),
    );
    $manifest['disclosureHash'] = aesirx_phase4_compute_disclosure_hash($manifest);
    return $manifest;
}

function aesirx_phase4_evaluate_negotiation(array $options, string $origin, array $request, bool $secGpcHeader): array {
    $opts = array_merge(aesirx_phase4_default_options(), $options);
    if (empty($opts['phase4_negotiation_enabled'])) {
        return array('ok' => false, 'status' => 403, 'code' => 'phase4_negotiation_disabled');
    }

    $manifest = aesirx_phase4_build_manifest($opts, $origin);
    $expectedHash = isset($request['expectedDisclosureHash']) ? (string) $request['expectedDisclosureHash'] : '';
    if ($expectedHash !== $manifest['disclosureHash']) {
        return array(
            'ok' => false,
            'status' => 409,
            'code' => 'disclosure_hash_mismatch',
            'currentDisclosureHash' => $manifest['disclosureHash'],
            'requiresHumanApproval' => true,
        );
    }

    $gpcActive = $secGpcHeader || !empty($request['gpcActive']);
    $defaultAction = isset($request['defaultAction']) ? (string) $request['defaultAction'] : 'reject-all';
    if ($defaultAction === 'reject-all') {
        return array(
            'ok' => true,
            'status' => 200,
            'outcome' => 'auto-reject',
            'gpcActive' => $gpcActive,
            'disclosureHash' => $manifest['disclosureHash'],
            'allowedPurposes' => array('strictly-necessary'),
            'requiresHumanApproval' => false,
        );
    }

    $proffered = isset($request['ieee7012AcceptedTerms']) && is_array($request['ieee7012AcceptedTerms'])
        ? $request['ieee7012AcceptedTerms']
        : array();
    if (in_array('IEEE-7012:FIRST-PARTY-ONLY', $proffered, true)) {
        return array(
            'ok' => true,
            'status' => 200,
            'outcome' => 'bounded-auto-accept',
            'matchedIeee7012Term' => 'IEEE-7012:FIRST-PARTY-ONLY',
            'gpcActive' => $gpcActive,
            'disclosureHash' => $manifest['disclosureHash'],
            'allowedPurposes' => array('strictly-necessary', 'first-party-analytics'),
            'requiresHumanApproval' => false,
        );
    }

    return array(
        'ok' => true,
        'status' => 200,
        'outcome' => 'escalate-to-human',
        'gpcActive' => $gpcActive,
        'disclosureHash' => $manifest['disclosureHash'],
        'allowedPurposes' => array('strictly-necessary'),
        'requiresHumanApproval' => true,
    );
}

if (function_exists('add_action')) {
    add_action('rest_api_init', function () {
        register_rest_route('aesirx-consent/v1', '/phase4/manifest', array(
            'methods' => 'GET',
            'permission_callback' => '__return_true',
            'callback' => function () {
                $opts = get_option('aesirx_consent_phase4_options', array());
                $origin = home_url();
                return rest_ensure_response(aesirx_phase4_build_manifest(is_array($opts) ? $opts : array(), $origin));
            },
        ));

        register_rest_route('aesirx-consent/v1', '/phase4/negotiate', array(
            'methods' => 'POST',
            'permission_callback' => '__return_true',
            'callback' => function ($req) {
                $opts = get_option('aesirx_consent_phase4_options', array());
                $origin = home_url();
                $secGpc = ((string) $req->get_header('sec-gpc')) === '1';
                $body = $req->get_json_params();
                $res = aesirx_phase4_evaluate_negotiation(
                    is_array($opts) ? $opts : array(),
                    $origin,
                    is_array($body) ? $body : array(),
                    $secGpc
                );
                return new WP_REST_Response($res, isset($res['status']) ? (int) $res['status'] : 200);
            },
        ));
    });
}
