<?php
/**
 * Phase 3 WordPress Server Bridge & Agent OS CMP Capabilities (AX-3 · 3.4.0 / 3.7.0).
 *
 * Inert by default (`enabled = false`, `agent_mutations_enabled = false`) so existing
 * sites and unprotected pages keep identical behavior until an administrator explicitly
 * opts in. Human consent withdrawal remains available even when agent mutations are
 * disabled for safe rollback.
 *
 * License: GPL-3.0-only
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'AESIRX_PHASE3_OPTION_KEY', 'aesirx_consent_phase3_options' );
define( 'AESIRX_PHASE3_DECISIONS_OPTION_KEY', 'aesirx_consent_phase3_decisions' );
define( 'AESIRX_PHASE3_RECEIPTS_OPTION_KEY', 'aesirx_consent_phase3_receipts' );
define( 'AESIRX_PHASE3_CONTRACT_VERSION', 'ao-1a-v1' );

/**
 * Returns normalized Phase 3 configuration with safe inert defaults.
 *
 * @return array<string, mixed>
 */
function aesirx_consent_phase3_get_config(): array {
    $raw = get_option( AESIRX_PHASE3_OPTION_KEY, [] );
    if ( ! is_array( $raw ) ) {
        $raw = [];
    }

    $protected_paths = [];
    if ( isset( $raw['protected_paths'] ) && is_string( $raw['protected_paths'] ) ) {
        $lines = preg_split( '/\r\n|\r|\n/', $raw['protected_paths'] );
        if ( is_array( $lines ) ) {
            foreach ( $lines as $line ) {
                $trimmed = trim( $line );
                if ( $trimmed !== '' && substr( $trimmed, 0, 1 ) === '/' ) {
                    $protected_paths[] = $trimmed;
                }
            }
        }
    } elseif ( isset( $raw['protected_paths'] ) && is_array( $raw['protected_paths'] ) ) {
        foreach ( $raw['protected_paths'] as $line ) {
            $trimmed = trim( (string) $line );
            if ( $trimmed !== '' && substr( $trimmed, 0, 1 ) === '/' ) {
                $protected_paths[] = $trimmed;
            }
        }
    }

    return [
        'enabled'                 => ! empty( $raw['enabled'] ),
        'agent_mutations_enabled' => ! empty( $raw['agent_mutations_enabled'] ),
        'native_enrollment'       => ! empty( $raw['native_enrollment'] ),
        'tenant_id'               => isset( $raw['tenant_id'] ) && is_string( $raw['tenant_id'] ) && trim( $raw['tenant_id'] ) !== ''
            ? sanitize_text_field( $raw['tenant_id'] )
            : 'default',
        'verifier_base_url'       => isset( $raw['verifier_base_url'] ) && is_string( $raw['verifier_base_url'] )
            ? esc_url_raw( trim( $raw['verifier_base_url'] ) )
            : '',
        'pinned_cmp_version'      => isset( $raw['pinned_cmp_version'] ) && is_string( $raw['pinned_cmp_version'] ) && trim( $raw['pinned_cmp_version'] ) !== ''
            ? sanitize_text_field( $raw['pinned_cmp_version'] )
            : '2.1.2',
        'protected_paths'         => array_values( array_unique( $protected_paths ) ),
        'agent_shared_secret'     => isset( $raw['agent_shared_secret'] ) && is_string( $raw['agent_shared_secret'] )
            ? trim( $raw['agent_shared_secret'] )
            : '',
    ];
}

/**
 * Sanitizes administrator-saved Phase 3 settings.
 *
 * @param mixed $input
 * @return array<string, mixed>
 */
function aesirx_consent_phase3_sanitize_options( $input ): array {
    $data = is_array( $input ) ? $input : [];
    $existing = get_option( AESIRX_PHASE3_OPTION_KEY, [] );
    if ( ! is_array( $existing ) ) {
        $existing = [];
    }

    $secret = isset( $data['agent_shared_secret'] ) && is_string( $data['agent_shared_secret'] ) && trim( $data['agent_shared_secret'] ) !== ''
        ? trim( $data['agent_shared_secret'] )
        : ( isset( $existing['agent_shared_secret'] ) ? (string) $existing['agent_shared_secret'] : '' );

    return [
        'enabled'                 => ! empty( $data['enabled'] ) ? 1 : 0,
        'agent_mutations_enabled' => ! empty( $data['agent_mutations_enabled'] ) ? 1 : 0,
        'native_enrollment'       => ! empty( $data['native_enrollment'] ) ? 1 : 0,
        'tenant_id'               => isset( $data['tenant_id'] ) ? sanitize_text_field( (string) $data['tenant_id'] ) : 'default',
        'verifier_base_url'       => isset( $data['verifier_base_url'] ) ? esc_url_raw( (string) $data['verifier_base_url'] ) : '',
        'pinned_cmp_version'      => isset( $data['pinned_cmp_version'] ) ? sanitize_text_field( (string) $data['pinned_cmp_version'] ) : '2.1.2',
        'protected_paths'         => isset( $data['protected_paths'] ) ? sanitize_textarea_field( (string) $data['protected_paths'] ) : '',
        'agent_shared_secret'     => $secret,
    ];
}

/**
 * Builds the versioned AO-1A capability payload exposed to the Agent OS CMP App
 * (never leaks secrets).
 *
 * @return array<string, mixed>
 */
function aesirx_consent_phase3_capabilities_payload(): array {
    $cfg = aesirx_consent_phase3_get_config();
    return [
        'contractVersion'              => AESIRX_PHASE3_CONTRACT_VERSION,
        'platform'                     => 'wordpress',
        'tenant'                       => $cfg['tenant_id'],
        'pinnedCmpVersion'             => $cfg['pinned_cmp_version'],
        'flags'                        => [
            'phase3Enabled'           => $cfg['enabled'],
            'agentMutationsEnabled'   => $cfg['enabled'] && $cfg['agent_mutations_enabled'],
            'nativeEnrollmentEnabled' => $cfg['enabled'] && $cfg['native_enrollment'],
        ],
        'verifierConfigured'           => $cfg['verifier_base_url'] !== '',
        'protectedPathCount'           => count( $cfg['protected_paths'] ),
        'supportedOriginWallets'       => [ 'concordium-idp', 'eudi-pid', 'eudi-age', 'google-mdl', 'apple-mdl' ],
        'humanWithdrawalAlwaysEnabled' => true,
    ];
}

/**
 * Checks whether a request path matches any administrator-configured protected route.
 *
 * @param string               $request_path
 * @param array<int, string>   $protected_paths
 * @return bool
 */
function aesirx_consent_phase3_is_protected_path( string $request_path, array $protected_paths ): bool {
    $normalized = '/' . ltrim( $request_path, '/' );
    foreach ( $protected_paths as $pattern ) {
        if ( substr( $pattern, -1 ) === '*' ) {
            $prefix = substr( $pattern, 0, -1 );
            if ( strpos( $normalized, $prefix ) === 0 ) {
                return true;
            }
        } elseif ( $normalized === $pattern ) {
            return true;
        }
    }
    return false;
}

/**
 * Records an authoritative human privacy decision for a principal + purpose + policyVersion.
 *
 * @param array<string, mixed> $params
 * @return array<string, mixed>
 */
function aesirx_consent_phase3_record_decision( array $params ): array {
    $cfg           = aesirx_consent_phase3_get_config();
    $principal_id  = sanitize_text_field( (string) ( $params['principalId'] ?? '' ) );
    $purpose       = sanitize_text_field( (string) ( $params['purpose'] ?? '' ) );
    $policy_ver    = sanitize_text_field( (string) ( $params['policyVersion'] ?? '1.0' ) );
    $decision_raw  = (string) ( $params['decision'] ?? 'deny' );
    $decision      = $decision_raw === 'allow' ? 'allow' : 'deny';

    if ( $principal_id === '' || $purpose === '' ) {
        return [ 'ok' => false, 'status' => 400, 'error' => 'principalId and purpose are required' ];
    }

    $decisions = get_option( AESIRX_PHASE3_DECISIONS_OPTION_KEY, [] );
    if ( ! is_array( $decisions ) ) {
        $decisions = [];
    }

    $choice_id = 'wp_choice_' . bin2hex( random_bytes( 12 ) );
    $now       = gmdate( 'c' );
    $record    = [
        'choiceId'      => $choice_id,
        'tenant'        => $cfg['tenant_id'],
        'principalId'   => $principal_id,
        'purpose'       => $purpose,
        'policyVersion' => $policy_ver,
        'decision'      => $decision,
        'recordedAt'    => $now,
        'updatedAt'     => $now,
    ];

    $decisions[ $choice_id ] = $record;
    update_option( AESIRX_PHASE3_DECISIONS_OPTION_KEY, $decisions, false );

    return [ 'ok' => true, 'status' => 201, 'choice' => $record ];
}

/**
 * Withdraws a human privacy decision. Always permitted even if Phase 3 agent
 * mutations have been rolled back / disabled.
 *
 * @param string $choice_id
 * @param string $principal_id
 * @return array<string, mixed>
 */
function aesirx_consent_phase3_withdraw_decision( string $choice_id, string $principal_id ): array {
    $decisions = get_option( AESIRX_PHASE3_DECISIONS_OPTION_KEY, [] );
    if ( ! is_array( $decisions ) || ! isset( $decisions[ $choice_id ] ) ) {
        return [ 'ok' => false, 'status' => 404, 'error' => 'Consent choice not found' ];
    }
    $record = $decisions[ $choice_id ];
    if ( (string) ( $record['principalId'] ?? '' ) !== $principal_id ) {
        return [ 'ok' => false, 'status' => 403, 'error' => 'Cross-principal withdrawal denied' ];
    }

    $record['decision']  = 'withdrawn';
    $record['updatedAt'] = gmdate( 'c' );
    $decisions[ $choice_id ] = $record;
    update_option( AESIRX_PHASE3_DECISIONS_OPTION_KEY, $decisions, false );

    return [ 'ok' => true, 'status' => 200, 'choice' => $record ];
}

/**
 * Returns true ONLY if an active, non-withdrawn `allow` decision exists for the
 * given principal, purpose, and exact policyVersion.
 */
function aesirx_consent_phase3_has_active_consent( string $principal_id, string $purpose, string $policy_ver = '1.0' ): bool {
    $decisions = get_option( AESIRX_PHASE3_DECISIONS_OPTION_KEY, [] );
    if ( ! is_array( $decisions ) ) {
        return false;
    }
    $latest = null;
    foreach ( $decisions as $rec ) {
        if (
            ( $rec['principalId'] ?? '' ) === $principal_id &&
            ( $rec['purpose'] ?? '' ) === $purpose &&
            ( $rec['policyVersion'] ?? '' ) === $policy_ver
        ) {
            if ( $latest === null || strcmp( (string) $rec['updatedAt'], (string) $latest['updatedAt'] ) >= 0 ) {
                $latest = $rec;
            }
        }
    }
    return is_array( $latest ) && ( $latest['decision'] ?? '' ) === 'allow';
}

/**
 * Relays a recorded human consent choice via an authorized agent with idempotency,
 * purpose/policyVersion pinning, principal separation, and safe feature-flag gating.
 *
 * @param array<string, mixed> $params
 * @param string               $auth_header
 * @return array<string, mixed>
 */
function aesirx_consent_phase3_relay_agent_consent( array $params, string $auth_header = '' ): array {
    $cfg = aesirx_consent_phase3_get_config();
    if ( ! $cfg['enabled'] || ! $cfg['agent_mutations_enabled'] ) {
        return [ 'ok' => false, 'status' => 503, 'error' => 'agent_mutations_disabled' ];
    }

    if ( $cfg['agent_shared_secret'] !== '' ) {
        $expected = 'Bearer ' . $cfg['agent_shared_secret'];
        if ( ! hash_equals( $expected, $auth_header ) ) {
            return [ 'ok' => false, 'status' => 401, 'error' => 'agent_authorization_required' ];
        }
    }

    $choice_id       = sanitize_text_field( (string) ( $params['choiceId'] ?? '' ) );
    $principal_id    = sanitize_text_field( (string) ( $params['principalId'] ?? '' ) );
    $actor_agent_did = sanitize_text_field( (string) ( $params['actorAgentDid'] ?? '' ) );
    $grant_id        = sanitize_text_field( (string) ( $params['grantId'] ?? '' ) );
    $purpose         = sanitize_text_field( (string) ( $params['purpose'] ?? '' ) );
    $policy_ver      = sanitize_text_field( (string) ( $params['policyVersion'] ?? '' ) );
    $action          = sanitize_text_field( (string) ( $params['action'] ?? 'relay-consent' ) );
    $idempotency_key = sanitize_text_field( (string) ( $params['idempotencyKey'] ?? '' ) );

    if ( $choice_id === '' || $principal_id === '' || $actor_agent_did === '' || $idempotency_key === '' ) {
        return [ 'ok' => false, 'status' => 400, 'error' => 'choiceId, principalId, actorAgentDid, and idempotencyKey are required' ];
    }

    $receipts = get_option( AESIRX_PHASE3_RECEIPTS_OPTION_KEY, [] );
    if ( ! is_array( $receipts ) ) {
        $receipts = [];
    }
    $idem_lookup = $choice_id . ':' . $idempotency_key;
    if ( isset( $receipts[ $idem_lookup ] ) ) {
        return [
            'ok'               => true,
            'status'           => 200,
            'idempotentReplay' => true,
            'receipt'          => $receipts[ $idem_lookup ],
        ];
    }

    $decisions = get_option( AESIRX_PHASE3_DECISIONS_OPTION_KEY, [] );
    if ( ! is_array( $decisions ) || ! isset( $decisions[ $choice_id ] ) ) {
        return [ 'ok' => false, 'status' => 404, 'error' => 'consent_choice_not_found' ];
    }
    $choice = $decisions[ $choice_id ];

    if ( (string) ( $choice['principalId'] ?? '' ) !== $principal_id ) {
        return [ 'ok' => false, 'status' => 403, 'error' => 'cross_principal_consent_denied' ];
    }
    if ( (string) ( $choice['purpose'] ?? '' ) !== $purpose ) {
        return [ 'ok' => false, 'status' => 403, 'error' => 'consent_purpose_changed' ];
    }
    if ( (string) ( $choice['policyVersion'] ?? '' ) !== $policy_ver ) {
        return [ 'ok' => false, 'status' => 403, 'error' => 'consent_policy_version_changed' ];
    }
    if ( ( $choice['decision'] ?? '' ) === 'withdrawn' && $action !== 'withdraw-consent' ) {
        return [ 'ok' => false, 'status' => 403, 'error' => 'consent_already_withdrawn' ];
    }

    $relayed_decision = $action === 'withdraw-consent' ? 'withdrawn' : (string) $choice['decision'];
    if ( $action === 'withdraw-consent' ) {
        $choice['decision']      = 'withdrawn';
        $choice['updatedAt']     = gmdate( 'c' );
        $decisions[ $choice_id ] = $choice;
        update_option( AESIRX_PHASE3_DECISIONS_OPTION_KEY, $decisions, false );
    }

    $receipt = [
        'receiptId'       => 'wp_rcpt_' . bin2hex( random_bytes( 12 ) ),
        'idempotencyKey'  => $idempotency_key,
        'tenant'          => $cfg['tenant_id'],
        'choiceId'        => $choice_id,
        'grantId'         => $grant_id,
        'principalId'     => $principal_id,
        'actorAgentDid'   => $actor_agent_did,
        'action'          => $action,
        'purpose'         => $purpose,
        'policyVersion'   => $policy_ver,
        'relayedDecision' => $relayed_decision,
        'executedAt'      => gmdate( 'c' ),
    ];

    $receipts[ $idem_lookup ] = $receipt;
    update_option( AESIRX_PHASE3_RECEIPTS_OPTION_KEY, $receipts, false );

    return [
        'ok'               => true,
        'status'           => 200,
        'idempotentReplay' => false,
        'receipt'          => $receipt,
    ];
}

// Register WordPress hooks only when running inside WordPress.
if ( function_exists( 'add_action' ) ) {
    add_action( 'admin_init', function (): void {
        if ( function_exists( 'register_setting' ) ) {
            register_setting(
                AESIRX_PHASE3_OPTION_KEY,
                AESIRX_PHASE3_OPTION_KEY,
                'aesirx_consent_phase3_sanitize_options'
            );
        }
    } );

    add_action( 'rest_api_init', function (): void {
        if ( ! function_exists( 'register_rest_route' ) ) {
            return;
        }

        register_rest_route( 'aesirx-consent/v1', '/phase3/capabilities', [
            'methods'             => 'GET',
            'permission_callback' => '__return_true',
            'callback'            => function () {
                return rest_ensure_response( aesirx_consent_phase3_capabilities_payload() );
            },
        ] );

        register_rest_route( 'aesirx-consent/v1', '/phase3/consent/decision', [
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => function ( $request ) {
                $params = $request->get_json_params();
                $res    = aesirx_consent_phase3_record_decision( is_array( $params ) ? $params : [] );
                return new WP_REST_Response( $res, (int) $res['status'] );
            },
        ] );

        register_rest_route( 'aesirx-consent/v1', '/phase3/consent/withdraw', [
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => function ( $request ) {
                $params = $request->get_json_params();
                $res    = aesirx_consent_phase3_withdraw_decision(
                    sanitize_text_field( (string) ( $params['choiceId'] ?? '' ) ),
                    sanitize_text_field( (string) ( $params['principalId'] ?? '' ) )
                );
                return new WP_REST_Response( $res, (int) $res['status'] );
            },
        ] );

        register_rest_route( 'aesirx-consent/v1', '/phase3/consent/relay', [
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => function ( $request ) {
                $params = $request->get_json_params();
                $auth   = (string) $request->get_header( 'authorization' );
                $res    = aesirx_consent_phase3_relay_agent_consent( is_array( $params ) ? $params : [], $auth );
                return new WP_REST_Response( $res, (int) $res['status'] );
            },
        ] );
    } );

    // Server-side protected route guard: completely inert when Phase 3 is disabled or path is unprotected.
    add_action( 'template_redirect', function (): void {
        $cfg = aesirx_consent_phase3_get_config();
        if ( ! $cfg['enabled'] || empty( $cfg['protected_paths'] ) ) {
            return;
        }
        $uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/';
        $path = (string) parse_url( $uri, PHP_URL_PATH );
        if ( ! aesirx_consent_phase3_is_protected_path( $path, $cfg['protected_paths'] ) ) {
            return;
        }

        $principal = isset( $_SERVER['HTTP_X_AESIRX_PRINCIPAL'] ) ? sanitize_text_field( (string) $_SERVER['HTTP_X_AESIRX_PRINCIPAL'] ) : '';
        $purpose   = isset( $_SERVER['HTTP_X_AESIRX_PURPOSE'] ) ? sanitize_text_field( (string) $_SERVER['HTTP_X_AESIRX_PURPOSE'] ) : 'site-access';
        $policy    = isset( $_SERVER['HTTP_X_AESIRX_POLICY_VERSION'] ) ? sanitize_text_field( (string) $_SERVER['HTTP_X_AESIRX_POLICY_VERSION'] ) : '1.0';

        if ( $principal === '' || ! aesirx_consent_phase3_has_active_consent( $principal, $purpose, $policy ) ) {
            status_header( 401 );
            header( 'Content-Type: application/json; charset=utf-8' );
            header( 'Cache-Control: no-store' );
            echo wp_json_encode( [
                'error'           => 'phase3_consent_or_proof_required',
                'contractVersion' => AESIRX_PHASE3_CONTRACT_VERSION,
                'tenant'          => $cfg['tenant_id'],
                'purpose'         => $purpose,
                'policyVersion'   => $policy,
            ] );
            exit;
        }
    } );
}
