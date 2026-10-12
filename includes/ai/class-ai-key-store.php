<?php
/**
 * Encrypted storage for BYOK API keys.
 *
 * Keys are encrypted at rest with AES-256-CBC using a key derived from the
 * site's wp-config salts (AUTH_KEY/AUTH_SALT). This keeps plaintext keys out of
 * the database; a DB dump alone does not expose them (the attacker also needs
 * wp-config.php). A wp-config constant per provider overrides the stored value.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_AI_Key_Store {

    const OPTION = 'digispot_ai_provider_keys'; // [ provider => encrypted_blob ]
    const CIPHER = 'aes-256-cbc';

    /** Per-provider wp-config override constants. */
    private static function const_for( string $provider ): string {
        return 'DIGISPOT_' . strtoupper( $provider ) . '_KEY';
    }

    private static function secret(): string {
        $material = ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . ( defined( 'AUTH_SALT' ) ? AUTH_SALT : '' );
        if ( '' === $material ) {
            $material = (string) get_option( 'digispot_ai_kdf_fallback' );
            if ( '' === $material ) {
                $material = wp_generate_password( 64, true, true );
                update_option( 'digispot_ai_kdf_fallback', $material, false );
            }
        }
        return hash( 'sha256', 'digispot-ai|' . $material, true ); // 32 bytes for AES-256.
    }

    public static function set( string $provider, string $api_key ): void {
        $keys = get_option( self::OPTION, array() );
        if ( ! is_array( $keys ) ) {
            $keys = array();
        }
        if ( '' === $api_key ) {
            unset( $keys[ $provider ] );
        } else {
            $keys[ $provider ] = self::encrypt( $api_key );
        }
        update_option( self::OPTION, $keys, false );
    }

    public static function get( string $provider ): string {
        // wp-config constant wins.
        $const = self::const_for( $provider );
        if ( defined( $const ) && constant( $const ) ) {
            return (string) constant( $const );
        }
        $keys = get_option( self::OPTION, array() );
        if ( is_array( $keys ) && ! empty( $keys[ $provider ] ) ) {
            return self::decrypt( $keys[ $provider ] );
        }
        return '';
    }

    public static function has( string $provider ): bool {
        return '' !== self::get( $provider );
    }

    // ---- Digispot managed account key (ext_…) ------------------------------
    // Released 1.0.0 kept this key in plaintext in `digispot_ext_key`. It now lives
    // encrypted in `digispot_ext_key_enc`; the old option is migrated on first read and
    // then removed. Keeping the new value out of the old option means a rollback to
    // 1.0.0 sees "not connected" (reconnect) instead of sending an encrypted blob as a
    // Bearer token.

    const MANAGED_OPTION_LEGACY = 'digispot_ext_key';
    const MANAGED_OPTION        = 'digispot_ext_key_enc';
    const MANAGED_CONST         = 'DIGISPOT_EXT_KEY';
    const ENC_PREFIX            = 'enc1:';

    public static function get_managed(): string {
        if ( defined( self::MANAGED_CONST ) && constant( self::MANAGED_CONST ) ) {
            return (string) constant( self::MANAGED_CONST );
        }
        $blob = (string) get_option( self::MANAGED_OPTION, '' );
        if ( '' !== $blob ) {
            return self::decrypt( $blob );
        }
        $legacy = (string) get_option( self::MANAGED_OPTION_LEGACY, '' );
        if ( '' === $legacy ) {
            return '';
        }
        $plain = 0 === strpos( $legacy, self::ENC_PREFIX ) ? self::decrypt( substr( $legacy, strlen( self::ENC_PREFIX ) ) ) : $legacy;
        if ( '' !== $plain ) {
            self::set_managed( $plain ); // migrate: encrypted copy in, plaintext out
        }
        return $plain;
    }

    public static function set_managed( string $key ): void {
        $key = trim( $key );
        delete_option( self::MANAGED_OPTION_LEGACY );
        if ( '' === $key ) {
            delete_option( self::MANAGED_OPTION );
            return;
        }
        update_option( self::MANAGED_OPTION, self::encrypt( $key ), false );
    }

    /**
     * A key is stored but can no longer be decrypted — almost always because the site's
     * AUTH_KEY/AUTH_SALT changed. The UI says so instead of silently showing "No key".
     */
    public static function unreadable( string $provider ): bool {
        if ( 'digispot' === $provider ) {
            if ( defined( self::MANAGED_CONST ) && constant( self::MANAGED_CONST ) ) {
                return false;
            }
            $blob = (string) get_option( self::MANAGED_OPTION, '' );
            return '' !== $blob && '' === self::decrypt( $blob );
        }
        $const = self::const_for( $provider );
        if ( defined( $const ) && constant( $const ) ) {
            return false;
        }
        $keys = get_option( self::OPTION, array() );
        return is_array( $keys ) && ! empty( $keys[ $provider ] ) && '' === self::decrypt( (string) $keys[ $provider ] );
    }

    /** Masked form for the settings UI: ••••••••last4. */
    public static function masked( string $provider ): string {
        $key = self::get( $provider );
        if ( '' === $key ) {
            return '';
        }
        $last4 = substr( $key, -4 );
        return str_repeat( '•', 8 ) . $last4;
    }

    private static function encrypt( string $plaintext ): string {
        $iv     = openssl_random_pseudo_bytes( openssl_cipher_iv_length( self::CIPHER ) );
        $cipher = openssl_encrypt( $plaintext, self::CIPHER, self::secret(), OPENSSL_RAW_DATA, $iv );
        return base64_encode( $iv . $cipher );
    }

    private static function decrypt( string $blob ): string {
        $raw    = base64_decode( $blob, true );
        if ( false === $raw ) {
            return '';
        }
        $ivlen  = openssl_cipher_iv_length( self::CIPHER );
        $iv     = substr( $raw, 0, $ivlen );
        $cipher = substr( $raw, $ivlen );
        $plain  = openssl_decrypt( $cipher, self::CIPHER, self::secret(), OPENSSL_RAW_DATA, $iv );
        return false === $plain ? '' : $plain;
    }
}
