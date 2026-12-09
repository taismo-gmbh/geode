<?php
/**
 * Opening hours of a local business: weekday table (closed or up to two time ranges per day),
 * cleaning, output as OpeningHoursSpecification and import from existing JSON-LD.
 *
 * Stored format: array( 'Monday' => array( 'closed' => bool, 'slots' => array( array( 'opens' => 'HH:MM',
 * 'closes' => 'HH:MM' ), ... ) ), ... ). Days without data are left out.
 *
 * @package Geode
 */

namespace Geode\Modules\Schema;

defined( 'ABSPATH' ) || exit;

final class Hours {

	const DAYS = array( 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday' );

	/** Time ranges per day. */
	const MAX_SLOTS = 2;

	/** Translated weekday names for the admin table. */
	public static function labels(): array {
		return array(
			'Monday'    => __( 'Monday', 'geode' ),
			'Tuesday'   => __( 'Tuesday', 'geode' ),
			'Wednesday' => __( 'Wednesday', 'geode' ),
			'Thursday'  => __( 'Thursday', 'geode' ),
			'Friday'    => __( 'Friday', 'geode' ),
			'Saturday'  => __( 'Saturday', 'geode' ),
			'Sunday'    => __( 'Sunday', 'geode' ),
		);
	}

	/** "9:00", "09:00:00" => "09:00"; "24:00" allowed as closing time. '' if invalid. */
	public static function time( $value ): string {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( ! preg_match( '/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $value, $m ) ) {
			return '';
		}
		$hour   = (int) $m[1];
		$minute = (int) $m[2];
		if ( $minute > 59 || $hour > 24 || ( 24 === $hour && 0 !== $minute ) ) {
			return '';
		}
		return sprintf( '%02d:%02d', $hour, $minute );
	}

	/**
	 * Clean an opening hours value. Invalid ranges are dropped; with $errors the caller gets a message per problem.
	 *
	 * @param mixed $value  Stored or submitted value (see class doc).
	 * @param array $errors Receives error messages.
	 */
	public static function clean( $value, array &$errors = array() ): array {
		$value  = is_array( $value ) ? $value : array();
		$labels = self::labels();
		$out    = array();
		foreach ( self::DAYS as $day ) {
			$item = isset( $value[ $day ] ) && is_array( $value[ $day ] ) ? $value[ $day ] : array();
			if ( ! empty( $item['closed'] ) ) {
				$out[ $day ] = array(
					'closed' => true,
					'slots'  => array(),
				);
				continue;
			}
			$slots = array();
			foreach ( array_values( isset( $item['slots'] ) && is_array( $item['slots'] ) ? $item['slots'] : array() ) as $slot ) {
				$slot   = is_array( $slot ) ? $slot : array();
				$opens  = isset( $slot['opens'] ) && is_scalar( $slot['opens'] ) ? trim( (string) $slot['opens'] ) : '';
				$closes = isset( $slot['closes'] ) && is_scalar( $slot['closes'] ) ? trim( (string) $slot['closes'] ) : '';
				if ( '' === $opens && '' === $closes ) {
					continue;
				}
				$opens  = self::time( $opens );
				$closes = self::time( $closes );
				if ( '' === $opens || '' === $closes || '24:00' === $opens || $opens === $closes ) {
					/* translators: %s: weekday */
					$errors[] = sprintf( __( '%s: each time range needs a valid opening and closing time (HH:MM).', 'geode' ), $labels[ $day ] );
					continue;
				}
				if ( count( $slots ) >= self::MAX_SLOTS ) {
					/* translators: 1: weekday, 2: number of time ranges */
					$errors[] = sprintf( __( '%1$s: at most %2$d time ranges per day.', 'geode' ), $labels[ $day ], self::MAX_SLOTS );
					break;
				}
				$slots[] = array(
					'opens'  => $opens,
					'closes' => $closes,
				);
			}
			if ( $slots ) {
				$out[ $day ] = array(
					'closed' => false,
					'slots'  => $slots,
				);
			}
		}
		return $out;
	}

	/**
	 * OpeningHoursSpecification list: days with the same time range share one entry. Closed days get
	 * opens and closes 00:00, as Google documents for "closed all day".
	 */
	public static function specification( array $hours ): array {
		$groups = array();
		foreach ( self::DAYS as $day ) {
			if ( ! isset( $hours[ $day ] ) ) {
				continue;
			}
			$slots = ! empty( $hours[ $day ]['closed'] ) ? array(
				array(
					'opens'  => '00:00',
					'closes' => '00:00',
				),
			) : (array) $hours[ $day ]['slots'];
			foreach ( $slots as $slot ) {
				$key = $slot['opens'] . '-' . $slot['closes'];
				if ( ! isset( $groups[ $key ] ) ) {
					$groups[ $key ] = array(
						'days'   => array(),
						'opens'  => $slot['opens'],
						'closes' => $slot['closes'],
					);
				}
				$groups[ $key ]['days'][] = $day;
			}
		}
		$out = array();
		foreach ( $groups as $group ) {
			$out[] = array(
				'@type'     => 'OpeningHoursSpecification',
				'dayOfWeek' => 1 === count( $group['days'] ) ? $group['days'][0] : $group['days'],
				'opens'     => $group['opens'],
				'closes'    => $group['closes'],
			);
		}
		return $out;
	}

	/**
	 * Opening hours from openingHoursSpecification of existing JSON-LD. Entries with validFrom/validThrough
	 * (special hours) are not taken over.
	 *
	 * @param mixed $specs One specification or a list.
	 * @return array{hours:array,notes:string[]}
	 */
	public static function from_schema( $specs ): array {
		$specs = is_array( $specs ) && ! Graph::is_list( $specs ) ? array( $specs ) : (array) $specs;
		$raw   = array();
		$notes = array();
		foreach ( $specs as $spec ) {
			if ( ! is_array( $spec ) ) {
				continue;
			}
			if ( ! empty( $spec['validFrom'] ) || ! empty( $spec['validThrough'] ) ) {
				$notes[] = __( 'Special opening hours (with validFrom or validThrough) were not taken over.', 'geode' );
				continue;
			}
			$opens  = self::time( $spec['opens'] ?? '' );
			$closes = self::time( $spec['closes'] ?? '' );
			$days   = $spec['dayOfWeek'] ?? array();
			foreach ( is_array( $days ) ? $days : array( $days ) as $day ) {
				$day = self::day( $day );
				if ( '' === $day || '' === $opens || '' === $closes ) {
					continue;
				}
				if ( '00:00' === $opens && '00:00' === $closes ) {
					$raw[ $day ] = array( 'closed' => true );
					continue;
				}
				if ( ! empty( $raw[ $day ]['closed'] ) ) {
					continue;
				}
				$raw[ $day ]['slots'][] = array(
					'opens'  => $opens,
					'closes' => $closes,
				);
			}
		}
		$errors = array();
		$hours  = self::clean( $raw, $errors );
		if ( $errors ) {
			$notes[] = __( 'Some opening hours could not be taken over (more than two time ranges or invalid times).', 'geode' );
		}
		return array(
			'hours' => $hours,
			'notes' => array_values( array_unique( $notes ) ),
		);
	}

	/** "https://schema.org/Monday", "Monday", "Mo" => "Monday"; '' if unknown. */
	private static function day( $value ): string {
		if ( is_array( $value ) ) {
			$value = $value['@id'] ?? ( $value['name'] ?? '' );
		}
		$value = is_scalar( $value ) ? strtolower( trim( (string) $value ) ) : '';
		$value = (string) preg_replace( '#^https?://schema\.org/#', '', $value );
		foreach ( self::DAYS as $day ) {
			if ( strtolower( $day ) === $value || substr( strtolower( $day ), 0, 2 ) === $value ) {
				return $day;
			}
		}
		return '';
	}
}
