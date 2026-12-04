<?php
/**
 * Standalone PHP CLI conformance test for the Phase 3 WordPress server bridge (AX-3).
 * Run with: php wp-content/plugins/aesirx-consent/tests/phase3-bridge-test.php
 */

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['__wp_options'] = [];

function get_option( string $key, $default = false ) {
    return array_key_exists( $key, $GLOBALS['__wp_options'] ) ? $GLOBALS['__wp_options'][ $key ] : $default;
}

function update_option( string $key, $value, $autoload = null ): bool {
    $GLOBALS['__wp_options'][ $key ] = $value;
    return true;
}

function sanitize_text_field( string $str ): string {
    return trim( strip_tags( $str ) );
}

function sanitize_textarea_field( string $str ): string {
    return trim( strip_tags( $str ) );
}

function esc_url_raw( string $url ): string {
    return filter_var( $url, FILTER_SANITIZE_URL ) ?: '';
}

require_once __DIR__ . '/../includes/phase3-bridge.php';

function assert_true( bool $cond, string $msg ): void {
    if ( ! $cond ) {
        fwrite( STDERR, "FAIL: {$msg}\n" );
        exit( 1 );
    }
}

// 1. Disabled by default; capabilities report truthful inert flags and no secrets
$caps = aesirx_consent_phase3_capabilities_payload();
assert_true( $caps['flags']['phase3Enabled'] === false, 'phase3Enabled must default to false' );
assert_true( $caps['flags']['agentMutationsEnabled'] === false, 'agentMutationsEnabled must default to false' );
assert_true( $caps['humanWithdrawalAlwaysEnabled'] === true, 'humanWithdrawalAlwaysEnabled must be true' );
assert_true( ! array_key_exists( 'agent_shared_secret', $caps ), 'capabilities must never expose shared secret' );

// 2. Protected path matching leaves unprotected routes untouched
assert_true( aesirx_consent_phase3_is_protected_path( '/members/report', [ '/members/*' ] ), 'wildcard prefix should match' );
assert_true( ! aesirx_consent_phase3_is_protected_path( '/public-blog', [ '/members/*' ] ), 'unprotected route must not match' );

// 3. Human consent decision + consent-before-tracking + agent mutations blocked while disabled
assert_true( ! aesirx_consent_phase3_has_active_consent( 'user-1', 'analytics', 'v1' ), 'no consent before opt-in' );
$dec = aesirx_consent_phase3_record_decision( [
    'principalId'   => 'user-1',
    'purpose'       => 'analytics',
    'policyVersion' => 'v1',
    'decision'      => 'allow',
] );
assert_true( $dec['ok'] === true, 'record decision should succeed' );
assert_true( aesirx_consent_phase3_has_active_consent( 'user-1', 'analytics', 'v1' ), 'active consent expected after allow' );

$blockedRelay = aesirx_consent_phase3_relay_agent_consent( [
    'choiceId'       => $dec['choice']['choiceId'],
    'principalId'    => 'user-1',
    'actorAgentDid'  => 'did:ccd:testnet:agent-1',
    'purpose'        => 'analytics',
    'policyVersion'  => 'v1',
    'idempotencyKey' => 'k-disabled',
] );
assert_true( $blockedRelay['status'] === 503, 'agent relay must return 503 when disabled' );

// 4. Enable Phase 3 + agent mutations with shared secret; test valid relay, idempotent retry, cross-principal denial
update_option( AESIRX_PHASE3_OPTION_KEY, [
    'enabled'                 => 1,
    'agent_mutations_enabled' => 1,
    'tenant_id'               => 'wp-site-1',
    'agent_shared_secret'     => 'top-secret-token',
] );

$unauth = aesirx_consent_phase3_relay_agent_consent( [
    'choiceId'       => $dec['choice']['choiceId'],
    'principalId'    => 'user-1',
    'actorAgentDid'  => 'did:ccd:testnet:agent-1',
    'purpose'        => 'analytics',
    'policyVersion'  => 'v1',
    'idempotencyKey' => 'k1',
], '' );
assert_true( $unauth['status'] === 401, 'missing bearer secret must return 401' );

$ok1 = aesirx_consent_phase3_relay_agent_consent( [
    'choiceId'       => $dec['choice']['choiceId'],
    'principalId'    => 'user-1',
    'actorAgentDid'  => 'did:ccd:testnet:agent-1',
    'purpose'        => 'analytics',
    'policyVersion'  => 'v1',
    'idempotencyKey' => 'k1',
], 'Bearer top-secret-token' );
assert_true( $ok1['ok'] === true && $ok1['idempotentReplay'] === false, 'first relay should succeed' );

$okRetry = aesirx_consent_phase3_relay_agent_consent( [
    'choiceId'       => $dec['choice']['choiceId'],
    'principalId'    => 'user-1',
    'actorAgentDid'  => 'did:ccd:testnet:agent-1',
    'purpose'        => 'analytics',
    'policyVersion'  => 'v1',
    'idempotencyKey' => 'k1',
], 'Bearer top-secret-token' );
assert_true( $okRetry['ok'] === true && $okRetry['idempotentReplay'] === true, 'idempotent retry should replay receipt' );
assert_true( $okRetry['receipt']['receiptId'] === $ok1['receipt']['receiptId'], 'receiptId must match on retry' );

$cross = aesirx_consent_phase3_relay_agent_consent( [
    'choiceId'       => $dec['choice']['choiceId'],
    'principalId'    => 'user-2',
    'actorAgentDid'  => 'did:ccd:testnet:agent-2',
    'purpose'        => 'analytics',
    'policyVersion'  => 'v1',
    'idempotencyKey' => 'k-cross',
], 'Bearer top-secret-token' );
assert_true( $cross['status'] === 403 && $cross['error'] === 'cross_principal_consent_denied', 'cross-principal relay denied' );

// 5. Rollback agent mutations OFF while verifying human withdrawal still works!
update_option( AESIRX_PHASE3_OPTION_KEY, [
    'enabled'                 => 1,
    'agent_mutations_enabled' => 0,
    'tenant_id'               => 'wp-site-1',
] );
$wd = aesirx_consent_phase3_withdraw_decision( $dec['choice']['choiceId'], 'user-1' );
assert_true( $wd['ok'] === true && $wd['choice']['decision'] === 'withdrawn', 'human withdrawal must succeed even after rollback' );
assert_true( ! aesirx_consent_phase3_has_active_consent( 'user-1', 'analytics', 'v1' ), 'withdrawn consent must disable tracking' );

echo "phase3-bridge-test (aesirxio/wordpress-consent-plugin): all checks passed\n";
