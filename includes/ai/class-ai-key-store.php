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
