<?php
/**
 * Scoped Bearer API Token Authentication for StoreGuard MCP.
 *
 * Tokens use format: sgmcp_<ro|rw>_<12-hex-id>_<40-hex-secret>.
 * The complete Bearer token is hashed with wp_hash_password() and verified with
 * wp_check_password(). IDs, prefixes, and scopes are compared with hash_equals().
 * Raw WordPress passwords or Application Passwords are never requested or stored.
 *
 * @package StoreGuard_MCP
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class StoreGuard_MCP_Auth {

    public const OPTION_TOKENS = 'storeguard_mcp_tokens';
    public const SCOPE_READ_ONLY = 'read_only';
    public const SCOPE_READ_WRITE = 'read_write';

    private const TOKEN_REGEX = '/^(sgmcp_ro|sgmcp_rw)_([a-f0-9]{12})_([a-f0-9]{40})$/';
    private const MAX_UPDATE_ATTEMPTS = 5;

    /**
     * Fetch current token records directly from the database.
     *
     * Authentication must not depend on a potentially stale option cache.
     * Database errors and malformed storage fail closed.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function get_tokens(): array {
        $state = self::read_token_state();
        return null === $state ? array() : $state['tokens'];
    }

    /**
     * Generate a token and persist a hash of the complete Bearer token.
     *
     * @param string $label Human-readable label.
     * @param string $scope Token scope.
     * @return array{token: string, record: array<string, mixed>}
     * @throws RuntimeException If the token cannot be persisted.
     */
    public static function generate_token( string $label, string $scope = self::SCOPE_READ_ONLY ): array {
        $scope = ( self::SCOPE_READ_WRITE === $scope ) ? self::SCOPE_READ_WRITE : self::SCOPE_READ_ONLY;
        $prefix = ( self::SCOPE_READ_WRITE === $scope ) ? 'sgmcp_rw' : 'sgmcp_ro';

        $clean_label = sanitize_text_field( $label );
        if ( '' === $clean_label ) {
            $clean_label = ( self::SCOPE_READ_WRITE === $scope ) ? 'Guarded Read-Write Client' : 'Read-Only Audit Client';
        }

        $id = bin2hex( random_bytes( 6 ) );
        $secret = bin2hex( random_bytes( 20 ) );
        $raw_token = sprintf( '%s_%s_%s', $prefix, $id, $secret );
        $masked = sprintf( '%s_%s_****************%s', $prefix, $id, substr( $secret, -4 ) );

        $record = array(
            'id'           => $id,
            'prefix'       => $prefix,
            'scope'        => $scope,
            'label'        => $clean_label,
            'masked'       => $masked,
            'secret_hash'  => wp_hash_password( $raw_token ),
            'created_at'   => gmdate( 'Y-m-d H:i:s' ),
            'created_by'   => get_current_user_id(),
            'last_used_at' => null,
            'revoked'      => false,
            'revoked_at'   => null,
        );

        $saved = self::mutate_tokens(
            static function ( array &$tokens ) use ( $id, $record ): bool {
                if ( array_key_exists( $id, $tokens ) ) {
                    return false;
                }
                $tokens[ $id ] = $record;
                return true;
            }
        );

        if ( ! $saved ) {
            throw new RuntimeException( 'Unable to persist the StoreGuard MCP token. Generate a new token and try again.' );
        }

        return array(
            'token'  => $raw_token,
            'record' => $record,
        );
    }

    /**
     * Revoke an existing token by ID without overwriting concurrent changes.
     *
     * @param string $token_id Token 12-hex identifier.
     * @return bool
     */
    public static function revoke_token( string $token_id ): bool {
        $token_id = sanitize_key( $token_id );

        return self::mutate_tokens(
            static function ( array &$tokens ) use ( $token_id ): bool {
                if ( ! isset( $tokens[ $token_id ] ) || ! is_array( $tokens[ $token_id ] ) || ! empty( $tokens[ $token_id ]['revoked'] ) ) {
                    return false;
                }
                $tokens[ $token_id ]['revoked'] = true;
                $tokens[ $token_id ]['revoked_at'] = gmdate( 'Y-m-d H:i:s' );
                return true;
            }
        );
    }

    /**
     * Extract Bearer token from REST request or server variables.
     *
     * @param WP_REST_Request $request Incoming REST request.
     * @return string|null
     */
    public static function extract_bearer_token( WP_REST_Request $request ): ?string {
        $candidates = array(
            $request->get_header( 'authorization' ),
            isset( $_SERVER['HTTP_AUTHORIZATION'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) ) : '',
            isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) : '',
        );

        foreach ( $candidates as $header ) {
            if ( is_string( $header ) && preg_match( '/^\s*Bearer\s+([^\s]+)\s*$/i', $header, $matches ) ) {
                return trim( $matches[1] );
            }
        }

        return null;
    }

    /**
     * Verify the complete Bearer token with wp_check_password().
     *
     * @param string $raw_token Incoming Bearer token.
     * @return array<string, mixed>|null Authenticated token context or null.
     */
    public static function verify_token( string $raw_token ): ?array {
        $raw_token = trim( $raw_token );
        if ( 1 !== preg_match( self::TOKEN_REGEX, $raw_token, $parts ) ) {
            return null;
        }

        $parsed_prefix = $parts[1];
        $parsed_id = $parts[2];
        $tokens = self::get_tokens();
        $matched = null;

        foreach ( $tokens as $record ) {
            if ( ! is_array( $record ) || empty( $record['id'] ) ) {
                continue;
            }
            if ( hash_equals( (string) $record['id'], $parsed_id ) ) {
                $matched = $record;
            }
        }

        if ( null === $matched || ! empty( $matched['revoked'] ) ) {
            return null;
        }

        if ( ! hash_equals( (string) ( $matched['prefix'] ?? '' ), $parsed_prefix ) ) {
            return null;
        }

        $secret_hash = (string) ( $matched['secret_hash'] ?? '' );
        if ( '' === $secret_hash || ! wp_check_password( $raw_token, $secret_hash ) ) {
            return null;
        }

        $expected_scope = ( 'sgmcp_rw' === $parsed_prefix ) ? self::SCOPE_READ_WRITE : self::SCOPE_READ_ONLY;
        if ( ! hash_equals( (string) ( $matched['scope'] ?? '' ), $expected_scope ) ) {
            return null;
        }

        self::touch_last_used( $parsed_id );

        return array(
            'id'     => $parsed_id,
            'prefix' => $parsed_prefix,
            'scope'  => $expected_scope,
            'label'  => (string) ( $matched['label'] ?? 'MCP Client' ),
        );
    }

    /**
     * Authenticate an incoming WP_REST_Request.
     *
     * @param WP_REST_Request $request Incoming REST request.
     * @return array<string, mixed>|null
     */
    public static function authenticate_request( WP_REST_Request $request ): ?array {
        $raw = self::extract_bearer_token( $request );
        if ( null === $raw || '' === $raw ) {
            return null;
        }
        return self::verify_token( $raw );
    }

    /**
     * Update usage metadata at most once every 60 seconds.
     *
     * The callback always receives freshly loaded records. The conditional write
     * cannot overwrite a revocation that occurs between the read and the write.
     *
     * @param string $token_id Token ID.
     */
    private static function touch_last_used( string $token_id ): void {
        self::mutate_tokens(
            static function ( array &$tokens ) use ( $token_id ): bool {
                if ( ! isset( $tokens[ $token_id ] ) || ! is_array( $tokens[ $token_id ] ) || ! empty( $tokens[ $token_id ]['revoked'] ) ) {
                    return false;
                }

                $last = $tokens[ $token_id ]['last_used_at'] ?? null;
                if ( is_string( $last ) && '' !== $last ) {
                    $ts = strtotime( $last . ' UTC' );
                    if ( false !== $ts && ( time() - $ts ) < 60 ) {
                        return false;
                    }
                }

                $tokens[ $token_id ]['last_used_at'] = gmdate( 'Y-m-d H:i:s' );
                return true;
            }
        );
    }

    /**
     * Read both the exact stored bytes and their decoded token records.
     *
     * @return array{raw: string|null, tokens: array}|null Null on storage failure.
     */
    private static function read_token_state(): ?array {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1',
                $wpdb->options,
                self::OPTION_TOKENS
            ),
            ARRAY_A
        );

        if ( '' !== $wpdb->last_error ) {
            return null;
        }
        if ( null === $row ) {
            return array( 'raw' => null, 'tokens' => array() );
        }

        $raw = (string) $row['option_value'];
        $tokens = maybe_unserialize( $raw );
        if ( ! is_array( $tokens ) ) {
            return null;
        }

        return array( 'raw' => $raw, 'tokens' => $tokens );
    }

    /**
     * Atomically mutate token storage using a byte-exact compare-and-swap.
     *
     * Every token writer uses this path, so generation, revocation, and usage
     * updates cannot restore stale records. A lost race retries from fresh data.
     *
     * @param callable $mutate Callback accepting records by reference; false skips the write.
     * @return bool Whether a mutation was persisted.
     */
    private static function mutate_tokens( callable $mutate ): bool {
        global $wpdb;

        for ( $attempt = 0; $attempt < self::MAX_UPDATE_ATTEMPTS; ++$attempt ) {
            $state = self::read_token_state();
            if ( null === $state ) {
                return false;
            }

            $tokens = $state['tokens'];
            if ( ! $mutate( $tokens ) ) {
                return false;
            }
            $serialized = maybe_serialize( $tokens );

            if ( null === $state['raw'] ) {
                $sql = $wpdb->prepare(
                    'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)',
                    $wpdb->options,
                    self::OPTION_TOKENS,
                    $serialized,
                    'no'
                );
            } else {
                $sql = $wpdb->prepare(
                    'UPDATE %i SET option_value = %s, autoload = %s WHERE option_name = %s AND BINARY option_value = BINARY %s',
                    $wpdb->options,
                    $serialized,
                    'no',
                    self::OPTION_TOKENS,
                    $state['raw']
                );
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared
            $written = $wpdb->query( $sql );
            if ( false === $written ) {
                return false;
            }
            if ( 1 === $written ) {
                wp_cache_delete( self::OPTION_TOKENS, 'options' );
                wp_cache_delete( 'alloptions', 'options' );
                wp_cache_delete( 'notoptions', 'options' );
                return true;
            }
        }

        return false;
    }
}
