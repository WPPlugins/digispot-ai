<?php
/**
 * FixPlan + Fix value objects.
 *
 * Typed wrappers around a validated FixPlan payload. Construct via
 * Digispot_FixPlan::from_array() which validates before building.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

require_once __DIR__ . '/class-fixplan-validator.php';

class Digispot_Fix {

    /** @var array */
    private $data;

    public function __construct( array $data ) {
        $this->data = $data;
    }

    public function id(): string { return (string) $this->data['fix_id']; }
    public function operation(): string { return (string) $this->data['operation']; }
    public function risk(): string { return (string) $this->data['risk']; }
    public function issue(): string { return (string) ( $this->data['issue'] ?? '' ); }
    public function rationale(): string { return (string) ( $this->data['rationale'] ?? '' ); }
    public function post_id(): ?int { return isset( $this->data['post_id'] ) ? (int) $this->data['post_id'] : null; }
    public function params(): array { return is_array( $this->data['params'] ?? null ) ? $this->data['params'] : array(); }
    public function impact(): array { return is_array( $this->data['impact'] ?? null ) ? $this->data['impact'] : array(); }

    public function param( string $key, $default = null ) {
        return $this->params()[ $key ] ?? $default;
    }

    public function to_array(): array { return $this->data; }
}

class Digispot_FixPlan {

    /** @var array */
    private $data;

    /** @var Digispot_Fix[] */
    private $fixes;

    private function __construct( array $data ) {
        $this->data  = $data;
        $this->fixes = array_map(
            function ( $f ) { return new Digispot_Fix( $f ); },
            $data['fixes']
        );
    }

    /**
     * Validate then build. Returns WP_Error if the payload is invalid.
     *
     * @return Digispot_FixPlan|WP_Error
     */
    public static function from_array( array $payload ) {
        $valid = Digispot_FixPlan_Validator::validate( $payload );
        if ( is_wp_error( $valid ) ) {
            return $valid;
        }
        return new self( $payload );
    }

    public function id(): string { return (string) $this->data['fix_plan_id']; }

    /** @return Digispot_Fix[] */
    public function fixes(): array { return $this->fixes; }

    public function fix( string $fix_id ): ?Digispot_Fix {
        foreach ( $this->fixes as $fix ) {
            if ( $fix->id() === $fix_id ) {
                return $fix;
            }
        }
        return null;
    }
}
