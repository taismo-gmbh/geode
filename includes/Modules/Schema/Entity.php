<?php
/**
 * The site entity (organization or person): settings with defaults, URL cleaning and the
 * entity node itself. Fixed @ids: {home}#organization or {home}#person. Organizations can use a
 * more specific schema.org type; local business types also get price range and opening hours.
 *
 * @package Geode
 */

namespace Geode\Modules\Schema;

use Geode\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class Entity {

	/** Settings keys that describe the entity. Only these can be written by geode/update-entity "fields". */
	const KEYS = array(
		'entity_type',
		'org_type',
		'name',
		'alternate_name',
		'legal_name',
		'url',
		'logo',
		'description',
		'slogan',
		'same_as',
		'telephone',
		'email',
		'street',
		'postal_code',
		'locality',
		'region',
		'country',
		'latitude',
		'longitude',
		'price_range',
		'vat_id',
		'founding_date',
		'tax_id',
		'duns',
		'lei_code',
		'naics',
		'iso6523',
		'employees',
		'publishing_principles',
		'ethics_policy',
		'corrections_policy',
		'ownership_funding',
		'actionable_feedback',
		'diversity_policy',
		'diversity_staffing',
		'job_title',
		'image',
	);

	/** Policy settings (URLs) => schema.org property of the organization (Yoast: *_policy_id, publishing_principles_id). */
	const POLICIES = array(
		'publishing_principles' => 'publishingPrinciples',
		'ethics_policy'         => 'ethicsPolicy',
		'corrections_policy'    => 'correctionsPolicy',
		'ownership_funding'     => 'ownershipFundingInfo',
		'actionable_feedback'   => 'actionableFeedbackPolicy',
		'diversity_policy'      => 'diversityPolicy',
		'diversity_staffing'    => 'diversityStaffingReport',
	);

	/** Identifier settings => schema.org property (Yoast: org-tax-id, org-duns, org-leicode, org-naics, org-iso). */
	const IDENTIFIERS = array(
		'tax_id'   => 'taxID',
		'duns'     => 'duns',
		'lei_code' => 'leiCode',
		'naics'    => 'naics',
		'iso6523'  => 'iso6523Code',
	);

	/**
	 * Organization types offered in the settings: schema.org type => true for LocalBusiness and its
	 * subtypes (they get opening hours and price range).
	 */
	const ORG_TYPES = array(
		'Organization'                => false,
		'Corporation'                 => false,
		'OnlineBusiness'              => false,
		'OnlineStore'                 => false,
		'NGO'                         => false,
		'EducationalOrganization'     => false,
		'MedicalOrganization'         => false,
		'GovernmentOrganization'      => false,
		'NewsMediaOrganization'       => false,
		'SportsOrganization'          => false,
		'PerformingGroup'             => false,
		'LocalBusiness'               => true,
		'ProfessionalService'         => true,
		'AccountingService'           => true,
		'LegalService'                => true,
		'Attorney'                    => true,
		'Notary'                      => true,
		'FinancialService'            => true,
		'InsuranceAgency'             => true,
		'RealEstateAgent'             => true,
		'EmploymentAgency'            => true,
		'TravelAgency'                => true,
		'MedicalBusiness'             => true,
		'Dentist'                     => true,
		'Physician'                   => true,
		'MedicalClinic'               => true,
		'Optician'                    => true,
		'Pharmacy'                    => true,
		'HealthAndBeautyBusiness'     => true,
		'BeautySalon'                 => true,
		'HairSalon'                   => true,
		'DaySpa'                      => true,
		'HomeAndConstructionBusiness' => true,
		'Electrician'                 => true,
		'GeneralContractor'           => true,
		'HousePainter'                => true,
		'Plumber'                     => true,
		'RoofingContractor'           => true,
		'HVACBusiness'                => true,
		'Locksmith'                   => true,
		'MovingCompany'               => true,
		'AutomotiveBusiness'          => true,
		'AutoRepair'                  => true,
		'AutoDealer'                  => true,
		'FoodEstablishment'           => true,
		'Restaurant'                  => true,
		'CafeOrCoffeeShop'            => true,
		'Bakery'                      => true,
		'BarOrPub'                    => true,
		'LodgingBusiness'             => true,
		'Hotel'                       => true,
		'Store'                       => true,
		'ChildCare'                   => true,
		'EntertainmentBusiness'       => true,
		'SportsActivityLocation'      => true,
		'ExerciseGym'                 => true,
		'SelfStorage'                 => true,
	);

	/** Transient (no expiry, so autoloaded) with resolved entity images: attachment id or URL hash => data. */
	const IMAGE_CACHE = 'geode_schema_images';

	/** @var array|null Merged settings of the schema module, per request. */
	private static $settings = null;

	/** Defaults of all schema module settings (entity fields, persons, hours, extra nodes, switches). */
	public static function defaults(): array {
		return array(
			'entity_type'      => 'organization',
			'org_type'         => 'Organization',
			'name'             => '',
			'alternate_name'   => '',
			'legal_name'       => '',
			'url'              => '',
			'logo'             => '',
			'description'      => '',
			'slogan'           => '',
			'same_as'          => array(),
			'telephone'        => '',
			'email'            => '',
			'street'           => '',
			'postal_code'      => '',
			'locality'         => '',
			'region'           => '',
			'country'          => '',
			'latitude'         => '',
			'longitude'        => '',
			'price_range'      => '',
			'vat_id'           => '',
			'founding_date'    => '',
			'tax_id'           => '',
			'duns'             => '',
			'lei_code'         => '',
			'naics'            => '',
			'iso6523'          => '',
			'employees'        => '',
			'publishing_principles' => '',
			'ethics_policy'    => '',
			'corrections_policy' => '',
			'ownership_funding' => '',
			'actionable_feedback' => '',
			'diversity_policy' => '',
			'diversity_staffing' => '',
			'job_title'        => '',
			'image'            => '',
			'persons'          => array(),
			'opening_hours'    => array(),
			'extra_nodes'      => array(),
			'search_action'    => true,
			'article_type'     => 'BlogPosting',
			'suppress_foreign' => true,
		);
	}

	/** Stored settings merged over the defaults. Read once per request. */
	public static function settings(): array {
		if ( null === self::$settings ) {
			self::$settings = array_merge( self::defaults(), Settings::module( Schema::ID ) );
		}
		return self::$settings;
	}

	public static function flush(): void {
		self::$settings = null;
	}

	public static function flush_images(): void {
		delete_transient( self::IMAGE_CACHE );
	}

	public static function is_person( array $s ): bool {
		return 'person' === ( $s['entity_type'] ?? '' );
	}

	/** schema.org type of an organization entity (validated against ORG_TYPES). */
	public static function org_type( array $s ): string {
		$type = isset( $s['org_type'] ) && is_string( $s['org_type'] ) ? $s['org_type'] : '';
		return isset( self::ORG_TYPES[ $type ] ) ? $type : 'Organization';
	}

	/** True if the entity is an organization of a LocalBusiness type (opening hours, price range). */
	public static function is_local( array $s ): bool {
		return ! self::is_person( $s ) && self::ORG_TYPES[ self::org_type( $s ) ];
	}

	/** Latitude (limit 90) or longitude (limit 180) as float, or null if empty, not numeric or out of range. */
	public static function coordinate( $value, float $limit ): ?float {
		$value = is_scalar( $value ) ? str_replace( ',', '.', trim( (string) $value ) ) : '';
		if ( '' === $value || ! is_numeric( $value ) ) {
			return null;
		}
		$number = (float) $value;
		return abs( $number ) <= $limit ? $number : null;
	}

	public static function id( array $s ): string {
		return Graph::id( self::is_person( $s ) ? 'person' : 'organization' );
	}

	public static function name( array $s ): string {
		$name = Context::text( $s['name'] ?? '' );
		return '' !== $name ? $name : Context::text( get_bloginfo( 'name' ) );
	}

	public static function url( array $s ): string {
		$url = self::clean_url( (string) ( $s['url'] ?? '' ) );
		return '' !== $url ? $url : Graph::base();
	}

	/**
	 * Whether the website represents the entity (its topic, not only its publisher). Organizations: always.
	 * Persons: if their URL is empty or on this site, i.e. a personal website, not a project run by a person.
	 */
	public static function represents_site( array $s ): bool {
		if ( ! self::is_person( $s ) ) {
			return true;
		}
		$url = self::clean_url( (string) ( $s['url'] ?? '' ) );
		if ( '' === $url ) {
			return true;
		}
		$host = static function ( string $address ): string {
			return (string) preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $address, PHP_URL_HOST ) ) );
		};
		return $host( $url ) === $host( home_url( '/' ) );
	}

	/** @return string[] Valid, unique profile URLs. */
	public static function same_as( array $s ): array {
		return self::url_list( $s['same_as'] ?? array() );
	}

	/** @return string[] Valid, unique absolute URLs from a list or a text with one URL per line. */
	public static function url_list( $list ): array {
		if ( is_string( $list ) ) {
			$list = preg_split( '/\r\n|\r|\n/', $list );
		}
		$out = array();
		foreach ( (array) $list as $url ) {
			$url = self::clean_url( is_scalar( $url ) ? (string) $url : '' );
			if ( '' !== $url && ! in_array( $url, $out, true ) ) {
				$out[] = $url;
			}
		}
		return $out;
	}

	/**
	 * Number of employees as QuantitativeValue: "25" => value, "11-50" => minValue/maxValue (Yoast stores ranges).
	 *
	 * @return array Empty if not set or not a number.
	 */
	public static function employees( string $value ): array {
		$value = trim( $value );
		if ( preg_match( '/^(\d+)\s*-\s*(\d+)$/', $value, $m ) ) {
			return array(
				'@type'    => 'QuantitativeValue',
				'minValue' => (int) $m[1],
				'maxValue' => (int) $m[2],
			);
		}
		if ( preg_match( '/^\d+$/', $value ) ) {
			return array(
				'@type' => 'QuantitativeValue',
				'value' => (int) $value,
			);
		}
		return array();
	}

	public static function founding_date( array $s ): string {
		$date = trim( (string) ( $s['founding_date'] ?? '' ) );
		return preg_match( '/^\d{4}(-\d{2}(-\d{2})?)?$/', $date ) ? $date : '';
	}

	/** PostalAddress or null if no address part is set. */
	public static function address( array $s ): ?array {
		$address = array(
			'@type'           => 'PostalAddress',
			'streetAddress'   => Context::text( $s['street'] ?? '' ),
			'postalCode'      => Context::text( $s['postal_code'] ?? '' ),
			'addressLocality' => Context::text( $s['locality'] ?? '' ),
			'addressRegion'   => Context::text( $s['region'] ?? '' ),
			'addressCountry'  => Context::text( $s['country'] ?? '' ),
		);
		$parts = array_slice( $address, 1 );
		return array_filter( $parts, 'strlen' ) ? $address : null;
	}

	/**
	 * Absolute http(s) URL or empty string. Keeps percent-encoding (unlike sanitize_text_field).
	 * The scheme must be given: esc_url_raw() would turn any word into "http://word".
	 */
	public static function clean_url( string $url ): string {
		$url = trim( $url );
		if ( ! preg_match( '#^https?://#i', $url ) ) {
			return '';
		}
		$url = esc_url_raw( $url, array( 'http', 'https' ) );
		if ( '' === $url ) {
			return '';
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return '';
		}
		return in_array( strtolower( (string) $parts['scheme'] ), array( 'http', 'https' ), true ) ? $url : '';
	}

	/**
	 * Image data (url, width, height, caption) for a setting value: attachment ID or URL. URLs from the
	 * media library are resolved to their attachment. Cached in a transient because it is needed on every page.
	 */
	public static function image_data( $value ): array {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( '' === $value ) {
			return array();
		}
		$url = '';
		if ( ctype_digit( $value ) ) {
			$key = $value;
		} else {
			$url = self::clean_url( $value );
			if ( '' === $url ) {
				return array();
			}
			$key = 'u' . md5( $url );
		}
		$cache = get_transient( self::IMAGE_CACHE );
		$cache = is_array( $cache ) ? $cache : array();
		if ( isset( $cache[ $key ] ) && is_array( $cache[ $key ] ) ) {
			return $cache[ $key ];
		}
		if ( '' === $url ) {
			$data = Graph::attachment( (int) $value );
		} else {
			$id   = attachment_url_to_postid( $url );
			$data = $id > 0 ? Graph::attachment( $id ) : array();
			$data = $data ? $data : array( 'url' => $url );
		}
		$cache[ $key ] = $data;
		set_transient( self::IMAGE_CACHE, $cache );
		return $data;
	}

	/** URL of an image setting value (attachment ID or URL), '' if none. For media fields and previews. */
	public static function image_url( $value ): string {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( '' !== $value && ctype_digit( $value ) ) {
			$url = wp_get_attachment_url( (int) $value );
			return $url ? (string) $url : '';
		}
		return self::clean_url( $value );
	}

	/**
	 * The entity node.
	 *
	 * @param array  $s        Settings (see settings()).
	 * @param string $logo_id  @id of the logo node, '' if none.
	 * @param string $image_id @id of the person image node, '' if none.
	 */
	public static function node( array $s, string $logo_id, string $image_id ): array {
		$person = self::is_person( $s );
		$node   = array(
			'@type'         => $person ? 'Person' : self::org_type( $s ),
			'@id'           => self::id( $s ),
			'name'          => self::name( $s ),
			'alternateName' => Context::text( $s['alternate_name'] ?? '' ),
		);
		if ( $person ) {
			$node['jobTitle'] = Context::text( $s['job_title'] ?? '' );
			$ref              = '' !== $image_id ? $image_id : $logo_id;
			if ( '' !== $ref ) {
				$node['image'] = array( '@id' => $ref );
			}
		} else {
			$node['legalName'] = Context::text( $s['legal_name'] ?? '' );
			if ( '' !== $logo_id ) {
				$node['logo']  = array( '@id' => $logo_id );
				$node['image'] = array( '@id' => $logo_id );
			}
		}
		$node['url']         = self::url( $s );
		$node['description'] = Context::text( $s['description'] ?? '' );
		$node['sameAs']      = self::same_as( $s );
		$node['telephone']   = Context::text( $s['telephone'] ?? '' );
		$node['email']       = sanitize_email( is_scalar( $s['email'] ?? '' ) ? (string) ( $s['email'] ?? '' ) : '' );
		$node['address']     = self::address( $s );
		if ( $person ) {
			return $node;
		}
		$node['foundingDate'] = self::founding_date( $s );
		$node['slogan']       = Context::text( $s['slogan'] ?? '' );
		$node['vatID']        = Context::text( $s['vat_id'] ?? '' );
		foreach ( self::IDENTIFIERS as $key => $property ) {
			$node[ $property ] = Context::text( $s[ $key ] ?? '' );
		}
		$node['numberOfEmployees'] = self::employees( (string) ( $s['employees'] ?? '' ) );
		foreach ( self::POLICIES as $key => $property ) {
			$node[ $property ] = self::clean_url( (string) ( $s[ $key ] ?? '' ) );
		}
		$founders             = Persons::founder_refs( $s );
		if ( $founders ) {
			$node['founder'] = 1 === count( $founders ) ? $founders[0] : $founders;
		}
		$lat = self::coordinate( $s['latitude'] ?? '', 90 );
		$lng = self::coordinate( $s['longitude'] ?? '', 180 );
		if ( null !== $lat && null !== $lng ) {
			$node['geo'] = array(
				'@type'     => 'GeoCoordinates',
				'latitude'  => $lat,
				'longitude' => $lng,
			);
		}
		if ( self::is_local( $s ) ) {
			$node['priceRange']                = Context::text( $s['price_range'] ?? '' );
			$node['openingHoursSpecification'] = Hours::specification( Hours::clean( $s['opening_hours'] ?? array() ) );
		}
		return $node;
	}
}
