<?php
/**
 * Admin page of the structured data module, in tabs: Organisation (fields plus "Fill from website"),
 * Persons, Opening hours, Additional schema, Import. Plain wp-admin markup; repeatable blocks are added and
 * removed by assets/admin.js, the styles are in assets/admin.css (both enqueued by Admin::enqueue()).
 * Every form posts to admin-post.php with a nonce and needs geode_manage; previews (detection, import plan)
 * and, after a failed save, the sanitized form values are kept per user in a transient.
 *
 * @package Geode
 */

namespace Geode\Modules\Schema;

use Geode\Admin\Admin;
use Geode\Core\Installer;
use Geode\Core\Settings;
use Geode\Core\Store;

defined( 'ABSPATH' ) || exit;

final class AdminPage {

	const TABS  = array( 'organisation', 'persons', 'hours', 'extra', 'import' );
	const NONCE = 'geode_schema';

	public static function init(): void {
		add_action( 'admin_post_geode_schema_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_geode_schema_detect', array( __CLASS__, 'handle_detect' ) );
		add_action( 'admin_post_geode_schema_import', array( __CLASS__, 'handle_import' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Page                                                               */
	/* ------------------------------------------------------------------ */

	public static function render( Schema $module ): void {
		$tab    = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'organisation'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tab of a settings page, changes nothing.
		$tab    = in_array( $tab, self::TABS, true ) ? $tab : 'organisation';
		$labels = array(
			'organisation' => __( 'Organisation', 'geode' ),
			'persons'      => __( 'Persons', 'geode' ),
			'hours'        => __( 'Opening hours', 'geode' ),
			'extra'        => __( 'Additional schema', 'geode' ),
			'import'       => __( 'Import', 'geode' ),
		);
		echo '<nav class="nav-tab-wrapper" style="margin-bottom:16px">';
		foreach ( $labels as $key => $label ) {
			echo '<a href="' . esc_url( self::url( $key ) ) . '" class="nav-tab' . ( $key === $tab ? ' nav-tab-active' : '' ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';

		$errors = self::unstash( 'errors', true );
		if ( is_array( $errors ) && $errors ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Nothing saved. Please correct:', 'geode' ) . '</strong></p><ul style="list-style:disc;padding-left:20px">';
			foreach ( $errors as $error ) {
				echo '<li>' . esc_html( (string) $error ) . '</li>';
			}
			echo '</ul></div>';
		}

		switch ( $tab ) {
			case 'persons':
				self::render_persons();
				break;
			case 'hours':
				self::render_hours();
				break;
			case 'extra':
				self::render_extra();
				break;
			case 'import':
				self::render_import();
				break;
			default:
				self::render_organisation();
		}
	}

	private static function render_organisation(): void {
		$s        = Entity::settings();
		$detected = isset( $_GET['geode_view'] ) ? self::unstash( 'detect' ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- shows this user's own preview, changes nothing.

		// Fill from website.
		echo '<div class="geode-repeat" style="padding:12px 16px">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
		self::hidden( 'geode_schema_detect', array( 'op' => 'preview' ) );
		submit_button( __( 'Fill from website', 'geode' ), 'secondary', 'submit', false );
		echo '</form> <span class="description">' . esc_html__( 'Looks for values for empty fields in the structured data of your home page, the Yoast SEO settings and WordPress. You see a preview first.', 'geode' ) . '</span>';

		if ( is_array( $detected ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			self::hidden( 'geode_schema_detect', array( 'op' => 'apply' ) );
			foreach ( (array) ( $detected['notes'] ?? array() ) as $note ) {
				echo '<p class="description">' . esc_html( (string) $note ) . '</p>';
			}
			if ( empty( $detected['rows'] ) ) {
				echo '<p>' . esc_html__( 'Nothing found.', 'geode' ) . '</p>';
			} else {
				echo '<table class="widefat striped geode-schema-table" style="margin:12px 0"><thead><tr><th style="width:30px"></th><th>' . esc_html__( 'Field', 'geode' ) . '</th><th>' . esc_html__( 'Current value', 'geode' ) . '</th><th>' . esc_html__( 'Detected value', 'geode' ) . '</th><th>' . esc_html__( 'Source', 'geode' ) . '</th></tr></thead><tbody>';
				$any = false;
				foreach ( $detected['rows'] as $row ) {
					$any = $any || $row['fill'];
					echo '<tr><td>' . ( $row['fill'] ? '<input type="checkbox" name="geode_keys[]" value="' . esc_attr( $row['key'] ) . '" checked />' : '' ) . '</td>';
					echo '<td>' . esc_html( (string) $row['label'] ) . '</td><td>' . wp_kses_post( self::value_html( $row['current'] ) ) . '</td><td>' . wp_kses_post( self::value_html( $row['detected'] ) );
					echo $row['fill'] ? '' : '<br /><span class="description">' . esc_html__( 'Kept: the field already has a value.', 'geode' ) . '</span>';
					echo '</td><td>' . esc_html( Detector::source_label( (string) $row['source'] ) ) . '</td></tr>';
				}
				echo '</tbody></table>';
				if ( $any ) {
					submit_button( __( 'Fill selected empty fields', 'geode' ), 'primary', 'submit', false );
				}
			}
			echo '</form>';
		}
		echo '</div>';

		// Entity fields.
		$groups = array(
			'basics'       => __( 'Basics', 'geode' ),
			'contact'      => __( 'Contact and location', 'geode' ),
			'organization' => __( 'Organization details', 'geode' ),
			'person'       => __( 'Person details', 'geode' ),
			'output'       => __( 'Output', 'geode' ),
		);
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::hidden( 'geode_schema_save', array( 'tab' => 'organisation' ) );
		$group = '';
		foreach ( Schema::fields() as $field ) {
			if ( ( $field['group'] ?? '' ) !== $group ) {
				echo '' === $group ? '' : '</tbody></table>';
				$group = (string) ( $field['group'] ?? '' );
				echo '<h2>' . esc_html( $groups[ $group ] ?? '' ) . '</h2><table class="form-table" role="presentation"><tbody>';
			}
			$key   = $field['key'];
			$value = $s[ $key ] ?? ( $field['default'] ?? '' );
			if ( 'media' === $field['type'] ) {
				$value = Entity::image_url( $value );
			}
			$id = 'geode-schema-' . $key;
			echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] ) . '</label></th><td>';
			Admin::render_input( $field, 'geode_settings[' . $key . ']', $id, $value );
			if ( ! empty( $field['description'] ) ) {
				echo '<p class="description">' . esc_html( $field['description'] ) . '</p>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		submit_button();
		echo '</form>';

		$context = Context::for_home();
		echo '<hr /><h2>' . esc_html__( 'Preview: graph of the home page', 'geode' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Exactly what GEODE prints on the home page with the saved settings. Other pages add their own web page, breadcrumb, image and article nodes.', 'geode' ) . '</p>';
		Schema::render_findings( Schema::check( $context ) );
		$json = wp_json_encode( Graph::document( $context ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		echo '<pre style="background:#f6f7f7;border:1px solid #dcdcde;padding:12px;max-width:900px;max-height:600px;overflow:auto;white-space:pre-wrap">' . esc_html( (string) $json ) . '</pre>';
	}

	private static function render_persons(): void {
		$s       = Entity::settings();
		$draft   = self::unstash( 'draft_persons', true );
		$persons = is_array( $draft ) ? $draft : Persons::all( $s );
		echo '<p>' . esc_html__( 'People of the organization: founders, management, authors, experts. Each person gets a stable @id; founders are named by the organization. A person linked to a WordPress user is the author of that user\'s articles, so no second author node is created.', 'geode' ) . '</p>';
		if ( Entity::is_person( $s ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'This website represents a person (Organisation tab). "Founder" and "works for" do not apply.', 'geode' ) . '</p></div>';
		}
		$users = get_users(
			array(
				'capability' => 'edit_posts',
				'number'     => 200,
				'orderby'    => 'display_name',
				'fields'     => array( 'ID', 'display_name' ),
			)
		);
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::hidden( 'geode_schema_save', array( 'tab' => 'persons' ) );
		echo '<div id="geode-persons">';
		foreach ( array_values( $persons ) as $i => $person ) {
			self::person_box( (string) $i, is_array( $person ) ? $person : array(), $users );
		}
		echo '</div>';
		echo '<p><button type="button" class="button" data-geode-add="geode-person-template" data-geode-list="geode-persons">' . esc_html__( 'Add person', 'geode' ) . '</button></p>';
		echo '<template id="geode-person-template">';
		self::person_box( '__i__', array(), $users );
		echo '</template>';
		submit_button();
		echo '</form>';
	}

	private static function person_box( string $i, array $person, array $users ): void {
		$name  = 'geode_persons[' . $i . ']';
		$id    = 'geode-person-' . $i;
		$value = static function ( string $key ) use ( $person ) {
			$v = $person[ $key ] ?? '';
			return is_array( $v ) ? implode( "\n", array_map( 'strval', $v ) ) : (string) $v;
		};
		$title = '' !== $value( 'name' ) ? $value( 'name' ) : __( 'New person', 'geode' );
		echo '<div class="geode-repeat"><h3>' . esc_html( $title ) . '</h3>';
		echo '<input type="hidden" name="' . esc_attr( $name . '[slug]' ) . '" value="' . esc_attr( $value( 'slug' ) ) . '" />';
		echo '<table class="form-table" role="presentation"><tbody>';
		$rows = array(
			'name'        => array( 'text', __( 'Name', 'geode' ), '' ),
			'job_title'   => array( 'list', __( 'Job title', 'geode' ), __( 'One per line.', 'geode' ) ),
			'image'       => array( 'media', __( 'Photo', 'geode' ), '' ),
			'url'         => array( 'text', __( 'URL', 'geode' ), __( 'Profile page or own website. Empty: author archive of the linked user. {home} stands for the address of this site, e.g. {home}/about-us/.', 'geode' ) ),
			'description' => array( 'textarea', __( 'Short description', 'geode' ), '' ),
			'same_as'     => array( 'url_list', __( 'Profiles (sameAs)', 'geode' ), __( 'One URL per line: LinkedIn, Wikidata, expert profiles.', 'geode' ) ),
			'email'       => array( 'email', __( 'Email', 'geode' ), __( 'Optional. Only if it may be public.', 'geode' ) ),
			'founder'     => array( 'checkbox', __( 'Founder', 'geode' ), __( 'Named as founder of the organization.', 'geode' ) ),
		);
		foreach ( $rows as $key => $row ) {
			$field_value = 'image' === $key ? Entity::image_url( $person['image'] ?? '' ) : ( 'founder' === $key ? ! empty( $person['founder'] ) : $value( $key ) );
			echo '<tr><th scope="row"><label for="' . esc_attr( $id . '-' . $key ) . '">' . esc_html( $row[1] ) . '</label></th><td>';
			$field = array(
				'type'  => $row[0],
				'label' => $row[1],
			);
			if ( 'list' === $row[0] ) {
				// Two short lines are enough for job titles.
				echo '<textarea id="' . esc_attr( $id . '-' . $key ) . '" name="' . esc_attr( $name . '[' . $key . ']' ) . '" rows="2" class="large-text">' . esc_textarea( (string) $field_value ) . '</textarea>';
			} else {
				Admin::render_input( $field, $name . '[' . $key . ']', $id . '-' . $key, $field_value );
			}
			if ( '' !== $row[2] ) {
				echo '<p class="description">' . esc_html( $row[2] ) . '</p>';
			}
			echo '</td></tr>';
		}
		$linked = (int) ( $person['user_id'] ?? 0 );
		echo '<tr><th scope="row"><label for="' . esc_attr( $id . '-user' ) . '">' . esc_html__( 'WordPress user', 'geode' ) . '</label></th><td><select id="' . esc_attr( $id . '-user' ) . '" name="' . esc_attr( $name . '[user_id]' ) . '"><option value="0">' . esc_html__( '(none)', 'geode' ) . '</option>';
		foreach ( $users as $user ) {
			echo '<option value="' . (int) $user->ID . '" ' . selected( $linked, (int) $user->ID, false ) . '>' . esc_html( (string) $user->display_name ) . '</option>';
		}
		echo '</select><p class="description">' . esc_html__( 'Articles of this user name this person as author.', 'geode' ) . '</p></td></tr>';
		echo '</tbody></table>';
		if ( '' !== $value( 'slug' ) && '__i__' !== $i ) {
			echo '<p class="description">@id: <code>' . esc_html( Graph::id( 'person-' . $value( 'slug' ) ) ) . '</code></p>';
		}
		echo '<p><button type="button" class="button-link geode-remove" style="color:#b32d2e">' . esc_html__( 'Remove person', 'geode' ) . '</button></p></div>';
	}

	private static function render_hours(): void {
		$s     = Entity::settings();
		$draft = self::unstash( 'draft_hours', true );
		$hours = is_array( $draft ) ? $draft : Hours::clean( $s['opening_hours'] ?? array() );
		if ( ! Entity::is_local( $s ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html(
				sprintf(
					/* translators: %s: schema.org type */
					__( 'Opening hours only apply to local businesses. The current type is %s: choose a local business type on the Organisation tab to output them.', 'geode' ),
					Entity::is_person( $s ) ? 'Person' : Entity::org_type( $s )
				)
			) . '</p></div>';
		}
		echo '<p>' . esc_html__( 'Regular opening hours. Leave a day empty if you do not want to state anything for it; tick "Closed" for days the business is closed.', 'geode' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::hidden( 'geode_schema_save', array( 'tab' => 'hours' ) );
		echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>' . esc_html__( 'Day', 'geode' ) . '</th><th>' . esc_html__( 'Closed', 'geode' ) . '</th><th>' . esc_html__( 'Opens', 'geode' ) . '</th><th>' . esc_html__( 'Closes', 'geode' ) . '</th><th>' . esc_html__( 'Opens (2nd)', 'geode' ) . '</th><th>' . esc_html__( 'Closes (2nd)', 'geode' ) . '</th></tr></thead><tbody>';
		foreach ( Hours::labels() as $day => $label ) {
			$item  = isset( $hours[ $day ] ) && is_array( $hours[ $day ] ) ? $hours[ $day ] : array();
			$slots = isset( $item['slots'] ) && is_array( $item['slots'] ) ? array_values( $item['slots'] ) : array();
			$name  = 'geode_hours[' . $day . ']';
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th>';
			echo '<td><input type="checkbox" name="' . esc_attr( $name . '[closed]' ) . '" value="1" ' . checked( ! empty( $item['closed'] ), true, false ) . ' aria-label="' . esc_attr( $label . ': ' . __( 'Closed', 'geode' ) ) . '" /></td>';
			$edges = array(
				'opens'  => __( 'Opens', 'geode' ),
				'closes' => __( 'Closes', 'geode' ),
			);
			for ( $n = 0; $n < Hours::MAX_SLOTS; $n++ ) {
				foreach ( $edges as $edge => $edge_label ) {
					$time = isset( $slots[ $n ][ $edge ] ) && is_scalar( $slots[ $n ][ $edge ] ) ? (string) $slots[ $n ][ $edge ] : '';
					echo '<td><input type="time" name="' . esc_attr( $name . '[slots][' . $n . '][' . $edge . ']' ) . '" value="' . esc_attr( $time ) . '" aria-label="' . esc_attr( $label . ' ' . $edge_label . ' ' . ( $n + 1 ) ) . '" /></td>';
				}
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
		submit_button();
		echo '</form>';
	}

	private static function render_extra(): void {
		$s     = Entity::settings();
		$built = Extra::built_ids( $s );
		$draft = self::unstash( 'draft_extra', true );
		$items = array();
		if ( is_array( $draft ) ) {
			$items = $draft;
		} else {
			foreach ( Extra::entries( $s ) as $entry ) {
				$items[] = array(
					'json'  => (string) wp_json_encode( $entry['node'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
					'scope' => $entry['scope'],
					'node'  => $entry['node'],
				);
			}
		}
		echo '<p>' . esc_html__( 'Further JSON-LD nodes for the graph, e.g. Brand, Service, OfferCatalog, Product, Book, Event or the FAQ of the home page. One node per box, each with @type. A missing @id is generated; "#name" means the home URL plus #name, also in nested references. {home} stands for the address of this site and stays in the saved text, e.g. {home}#brand or {home}/about-us/. A node with the @id of a node GEODE builds (organization, website, a person, the home page) adds its properties to that node, as the custom JSON-LD of a page does.', 'geode' ) . '</p>';
		echo '<p class="description">' . esc_html__( '@ids built by GEODE:', 'geode' ) . ' <code>' . implode( '</code> <code>', array_map( 'esc_html', $built ) ) . '</code></p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::hidden( 'geode_schema_save', array( 'tab' => 'extra' ) );
		echo '<div id="geode-extra">';
		foreach ( array_values( $items ) as $i => $item ) {
			self::extra_box( (string) $i, is_array( $item ) ? $item : array(), $built );
		}
		echo '</div>';
		echo '<p><button type="button" class="button" data-geode-add="geode-extra-template" data-geode-list="geode-extra">' . esc_html__( 'Add node', 'geode' ) . '</button></p>';
		echo '<template id="geode-extra-template">';
		self::extra_box( '__i__', array(), $built );
		echo '</template>';
		submit_button();
		echo '</form>';
	}

	private static function extra_box( string $i, array $item, array $built ): void {
		$name  = 'geode_extra[' . $i . ']';
		$node  = isset( $item['node'] ) && is_array( $item['node'] ) ? $item['node'] : json_decode( (string) ( $item['json'] ?? '' ), true );
		$info  = is_array( $node ) ? Extra::describe( $node, $built ) : null;
		$scope = 'home' === ( $item['scope'] ?? '' ) ? 'home' : 'all';
		echo '<div class="geode-repeat">';
		if ( $info ) {
			echo '<h3>' . esc_html( '' !== $info['type'] ? $info['type'] : __( 'Extension', 'geode' ) ) . ' <code style="font-weight:400;font-size:12px">' . esc_html( $info['id'] ) . '</code>';
			if ( $info['extends'] ) {
				echo ' <span class="description" style="font-weight:400">' . esc_html__( 'extends a node built by GEODE', 'geode' ) . '</span>';
			}
			echo '</h3>';
		} else {
			echo '<h3>' . esc_html__( 'New node', 'geode' ) . '</h3>';
		}
		echo '<textarea name="' . esc_attr( $name . '[json]' ) . '" rows="8" class="large-text code" aria-label="JSON-LD" placeholder="' . esc_attr( '{"@type": "Brand", "@id": "#brand", "name": "..."}' ) . '">' . esc_textarea( (string) ( $item['json'] ?? '' ) ) . '</textarea>';
		echo '<p><label>' . esc_html__( 'Show on', 'geode' ) . ' <select name="' . esc_attr( $name . '[scope]' ) . '"><option value="all" ' . selected( $scope, 'all', false ) . '>' . esc_html__( 'all pages', 'geode' ) . '</option><option value="home" ' . selected( $scope, 'home', false ) . '>' . esc_html__( 'home page only', 'geode' ) . '</option></select></label>';
		echo ' &nbsp; <button type="button" class="button-link geode-remove" style="color:#b32d2e">' . esc_html__( 'Remove node', 'geode' ) . '</button></p></div>';
	}

	private static function render_import(): void {
		$view = isset( $_GET['geode_view'] ) ? sanitize_key( wp_unslash( $_GET['geode_view'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- shows this user's own preview or result, changes nothing.
		echo '<h2>' . esc_html__( 'Import from current website', 'geode' ) . '</h2>';
		echo '<p>' . esc_html__( 'Reads the structured data your home page printed before GEODE (Yoast SEO, Rank Math, All in One SEO, custom code) and takes it over: organization fields, persons, opening hours and all further nodes. Empty fields are filled; you see a preview first.', 'geode' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::hidden( 'geode_schema_import', array( 'op' => 'site_preview' ) );
		submit_button( __( 'Read home page (preview)', 'geode' ), 'secondary', 'submit', false );
		echo '</form>';

		if ( 'result' === $view ) {
			$result = self::unstash( 'result' );
			if ( is_array( $result ) ) {
				echo '<div class="notice notice-success inline"><p>' . esc_html(
					sprintf(
						/* translators: 1: number of fields, 2: persons added, 3: persons updated, 4: nodes added, 5: nodes replaced */
						__( 'Imported: %1$d fields, %2$d persons added, %3$d persons updated, %4$d additional nodes added, %5$d replaced.', 'geode' ),
						count( (array) $result['fields'] ),
						(int) $result['persons_added'],
						(int) $result['persons_updated'],
						(int) $result['nodes_added'],
						(int) $result['nodes_replaced']
					)
				) . ( $result['opening_hours'] ? ' ' . esc_html__( 'Opening hours set.', 'geode' ) : '' ) . '</p></div>';
				foreach ( (array) $result['notes'] as $note ) {
					echo '<div class="notice notice-warning inline"><p>' . esc_html( (string) $note ) . '</p></div>';
				}
			}
		}
		if ( 'plan' === $view ) {
			$plan = self::unstash( 'plan' );
			if ( is_array( $plan ) ) {
				self::render_plan( $plan );
			}
		}

		echo '<hr /><h2>' . esc_html__( 'Import per page', 'geode' ) . '</h2>';
		echo '<p>' . esc_html__( 'Reads published pages in batches. Nodes that belong to one page only (e.g. FAQ, video, product, event) go to the custom JSON-LD of that page; global nodes and nodes GEODE builds itself are left out. Pages that already have custom JSON-LD are skipped unless you overwrite. Run the home page import first, so global nodes are recognized.', 'geode' ) . '</p>';
		$pages  = 'pages' === $view ? self::unstash( 'pages' ) : null;
		$offset = is_array( $pages ) && empty( $pages['done'] ) ? (int) $pages['next_offset'] : 0;
		$dry    = is_array( $pages ) ? ! empty( $pages['dry_run'] ) : true;
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::hidden( 'geode_schema_import', array( 'op' => 'pages' ) );
		echo '<p><label>' . esc_html__( 'Start at page', 'geode' ) . ' <input type="number" name="geode_offset" min="0" value="' . (int) $offset . '" class="small-text" /></label> &nbsp; ';
		echo '<label>' . esc_html__( 'Pages per batch', 'geode' ) . ' <input type="number" name="geode_limit" min="1" max="' . (int) Importer::MAX_BATCH . '" value="' . (int) Importer::BATCH . '" class="small-text" /></label> &nbsp; ';
		echo '<label><input type="checkbox" name="geode_dry_run" value="1" ' . checked( $dry, true, false ) . ' /> ' . esc_html__( 'Preview only', 'geode' ) . '</label> &nbsp; ';
		echo '<label><input type="checkbox" name="geode_overwrite" value="1" /> ' . esc_html__( 'Overwrite existing custom JSON-LD', 'geode' ) . '</label></p>';
		submit_button( $offset > 0 ? __( 'Next batch', 'geode' ) : __( 'Run batch', 'geode' ), 'secondary', 'submit', false );
		echo '</form>';
		if ( is_array( $pages ) ) {
			self::render_pages_result( $pages );
		}
	}

	private static function render_plan( array $plan ): void {
		$s        = Entity::settings();
		$defaults = Entity::defaults();
		$labels   = Detector::labels();
		$names    = array(
			'yoast'     => 'Yoast SEO',
			'rank-math' => 'Rank Math',
			'aioseo'    => 'All in One SEO',
			'other'     => __( 'custom code or another plugin', 'geode' ),
		);
		echo '<div class="geode-repeat" style="padding:12px 16px;max-width:1100px"><h3>' . esc_html__( 'Preview of the import', 'geode' ) . '</h3>';
		echo '<p>';
		foreach ( (array) $plan['blocks'] as $n => $block ) {
			echo esc_html(
				sprintf(
					/* translators: 1: block number, 2: source, 3: number of nodes */
					__( 'Block %1$d: %2$s, %3$d nodes.', 'geode' ),
					$n + 1,
					$names[ $block['source'] ] ?? $block['source'],
					(int) $block['nodes']
				)
			);
			echo '' !== $block['error'] ? ' <strong>' . esc_html( __( 'Invalid JSON:', 'geode' ) . ' ' . $block['error'] ) . '</strong>' : '';
			echo '<br />';
		}
		echo '</p>';

		if ( $plan['fields'] ) {
			echo '<h4>' . esc_html__( 'Organisation fields', 'geode' ) . '</h4><table class="widefat striped geode-schema-table"><thead><tr><th>' . esc_html__( 'Field', 'geode' ) . '</th><th>' . esc_html__( 'Current value', 'geode' ) . '</th><th>' . esc_html__( 'Imported value', 'geode' ) . '</th></tr></thead><tbody>';
			foreach ( $plan['fields'] as $key => $value ) {
				$now   = $s[ $key ] ?? '';
				$empty = null === $now || '' === $now || array() === $now || $now === ( $defaults[ $key ] ?? '' );
				echo '<tr><td>' . esc_html( $labels[ $key ] ?? $key ) . '</td><td>' . wp_kses_post( self::value_html( $now ) ) . '</td><td>' . wp_kses_post( self::value_html( $value ) );
				echo $empty || $now === $value ? '' : '<br /><span class="description">' . esc_html__( 'Only with "overwrite".', 'geode' ) . '</span>';
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}
		if ( $plan['persons'] ) {
			echo '<h4>' . esc_html__( 'Persons', 'geode' ) . '</h4><ul style="list-style:disc;padding-left:20px">';
			foreach ( $plan['persons'] as $person ) {
				$user = $person['user_id'] ? get_userdata( (int) $person['user_id'] ) : false;
				echo '<li><strong>' . esc_html( $person['name'] ) . '</strong> <code>' . esc_html( Graph::id( 'person-' . $person['slug'] ) ) . '</code>';
				echo $person['founder'] ? ' ' . esc_html__( '(founder)', 'geode' ) : '';
				/* translators: %s: user display name */
				echo $user ? ' ' . esc_html( sprintf( __( 'linked to user %s', 'geode' ), $user->display_name ) ) : '';
				echo '</li>';
			}
			echo '</ul>';
		}
		if ( $plan['opening_hours'] ) {
			$parts = array();
			foreach ( Hours::specification( $plan['opening_hours'] ) as $spec ) {
				$parts[] = implode( ', ', (array) $spec['dayOfWeek'] ) . ' ' . $spec['opens'] . '–' . $spec['closes'];
			}
			echo '<h4>' . esc_html__( 'Opening hours', 'geode' ) . '</h4><p>' . esc_html( implode( '; ', $parts ) ) . '</p>';
		}
		if ( $plan['extra_nodes'] ) {
			$existing = Extra::ids( $s );
			$built    = Extra::built_ids( $s );
			foreach ( $plan['persons'] as $person ) {
				$built[] = Graph::id( 'person-' . $person['slug'] );
			}
			echo '<h4>' . esc_html__( 'Additional schema', 'geode' ) . '</h4><table class="widefat striped geode-schema-table"><thead><tr><th>@type</th><th>@id</th><th>' . esc_html__( 'Shown on', 'geode' ) . '</th><th>' . esc_html__( 'Status', 'geode' ) . '</th></tr></thead><tbody>';
			foreach ( $plan['extra_nodes'] as $item ) {
				$node = json_decode( (string) $item['json'], true );
				$info = Extra::describe( is_array( $node ) ? $node : array(), $built );
				if ( in_array( $info['id'], $existing, true ) ) {
					$status = __( 'exists, only with "overwrite"', 'geode' );
				} else {
					$status = $info['extends'] ? __( 'extends a node built by GEODE', 'geode' ) : __( 'new', 'geode' );
				}
				echo '<tr><td>' . esc_html( '' !== $info['type'] ? $info['type'] : '–' ) . '</td><td><code>' . esc_html( $info['id'] ) . '</code></td><td>' . esc_html( 'home' === $item['scope'] ? __( 'home page only', 'geode' ) : __( 'all pages', 'geode' ) ) . '</td><td>' . esc_html( $status ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		if ( $plan['skipped'] ) {
			echo '<h4>' . esc_html__( 'Left out (GEODE builds them)', 'geode' ) . '</h4><p>';
			foreach ( $plan['skipped'] as $skipped ) {
				echo esc_html( $skipped['type'] ) . ' <code>' . esc_html( $skipped['id'] ) . '</code><br />';
			}
			echo '</p>';
		}
		foreach ( (array) $plan['notes'] as $note ) {
			echo '<p class="description">' . esc_html( (string) $note ) . '</p>';
		}
		echo '<div class="notice notice-warning inline"><p>' . esc_html( Importer::source_note( (array) $plan['sources'] ) ) . '</p></div>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::hidden( 'geode_schema_import', array( 'op' => 'site_apply' ) );
		echo '<p><label><input type="checkbox" name="geode_overwrite" value="1" /> ' . esc_html__( 'Overwrite fields, persons and nodes that already have a value', 'geode' ) . '</label></p>';
		submit_button( __( 'Apply import', 'geode' ), 'primary', 'submit', false );
		echo '</form></div>';
	}

	private static function render_pages_result( array $pages ): void {
		$labels = array(
			'stored'      => __( 'stored', 'geode' ),
			'would_store' => __( 'would be stored', 'geode' ),
			'kept'        => __( 'skipped: has custom JSON-LD', 'geode' ),
			'nothing'     => __( 'nothing to import', 'geode' ),
			'unchanged'   => __( 'unchanged', 'geode' ),
			'error'       => __( 'error', 'geode' ),
		);
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: first page number, 2: last page number, 3: total pages */
				__( 'Pages %1$d to %2$d of %3$d.', 'geode' ),
				(int) $pages['offset'] + 1,
				(int) $pages['next_offset'],
				(int) $pages['total']
			)
		) . ( ! empty( $pages['dry_run'] ) ? ' ' . esc_html__( 'Preview: nothing was saved.', 'geode' ) : '' ) . ( ! empty( $pages['done'] ) ? ' ' . esc_html__( 'All pages done.', 'geode' ) : '' ) . '</p>';
		echo '<table class="widefat striped geode-schema-table" style="max-width:1100px"><thead><tr><th>' . esc_html__( 'Page', 'geode' ) . '</th><th>' . esc_html__( 'Status', 'geode' ) . '</th><th>' . esc_html__( 'Nodes', 'geode' ) . '</th><th>' . esc_html__( 'Types', 'geode' ) . '</th></tr></thead><tbody>';
		foreach ( (array) $pages['items'] as $item ) {
			echo '<tr><td><a href="' . esc_url( (string) $item['url'] ) . '">' . esc_html( (string) $item['url'] ) . '</a></td><td>' . esc_html( $labels[ $item['status'] ] ?? $item['status'] );
			echo isset( $item['error'] ) ? '<br />' . esc_html( (string) $item['error'] ) : '';
			echo '</td><td>' . (int) ( $item['nodes'] ?? 0 ) . '</td><td>' . esc_html( implode( ', ', (array) ( $item['types'] ?? array() ) ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ( empty( $pages['dry_run'] ) && array_filter(
			(array) $pages['items'],
			static function ( $item ) {
				return 'stored' === $item['status'];
			}
		) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( Importer::source_note( array( 'other' ) ) ) . '</p></div>';
		}
	}

	/* ------------------------------------------------------------------ */
	/* Actions                                                            */
	/* ------------------------------------------------------------------ */

	public static function handle_save(): void {
		self::guard();
		check_admin_referer( self::NONCE );
		$tab    = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : '';
		$errors = array();
		switch ( $tab ) {
			case 'organisation':
				$next = array();
				foreach ( Schema::fields() as $field ) {
					$key = $field['key'];
					if ( ! isset( $_POST['geode_settings'][ $key ] ) ) {
						continue;
					}
					// Sanitized when read, by the definition of the field (entity fields are validated, too).
					$raw = wp_unslash( $_POST['geode_settings'][ $key ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in the next statement by clean_entity_value() or sanitize_field().
					if ( in_array( $key, Entity::KEYS, true ) ) {
						$clean = Schema::clean_entity_value( $key, $raw );
						if ( is_wp_error( $clean ) ) {
							$errors[] = $field['label'] . ': ' . $clean->get_error_message();
							continue;
						}
					} else {
						$clean = Settings::sanitize_field( $field, $raw );
					}
					// A media field shows the URL of a stored attachment ID: unchanged URL keeps the ID.
					if ( 'media' === $field['type'] && is_string( $clean ) && Entity::image_url( Entity::settings()[ $key ] ?? '' ) === $clean ) {
						continue;
					}
					$next[ $key ] = $clean;
				}
				if ( $errors ) {
					break;
				}
				foreach ( $next as $key => $value ) {
					Store::set_setting( Schema::ID, $key, $value, 'ui' );
				}
				break;

			case 'persons':
				// Sanitized first (draft_persons()), then validated; only the sanitized values are kept for correction.
				$input   = isset( $_POST['geode_persons'] ) && is_array( $_POST['geode_persons'] ) ? self::draft_persons( wp_unslash( $_POST['geode_persons'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized field by field in draft_persons().
				$persons = Persons::clean_list( $input, $errors );
				if ( $errors ) {
					self::stash( 'draft_persons', $input );
					break;
				}
				Store::set_setting( Schema::ID, 'persons', $persons, 'ui' );
				break;

			case 'hours':
				$input = isset( $_POST['geode_hours'] ) && is_array( $_POST['geode_hours'] ) ? self::draft_hours( wp_unslash( $_POST['geode_hours'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized field by field in draft_hours().
				$hours = Hours::clean( $input, $errors );
				if ( $errors ) {
					self::stash( 'draft_hours', $input );
					break;
				}
				Store::set_setting( Schema::ID, 'opening_hours', $hours, 'ui' );
				break;

			case 'extra':
				$items = isset( $_POST['geode_extra'] ) && is_array( $_POST['geode_extra'] ) ? self::draft_extra( wp_unslash( $_POST['geode_extra'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized field by field in draft_extra().
				$clean = Extra::clean_list( $items, Entity::settings(), $errors );
				if ( $errors ) {
					self::stash( 'draft_extra', $items );
					break;
				}
				Store::set_setting( Schema::ID, 'extra_nodes', $clean, 'ui' );
				break;

			default:
				self::redirect( 'organisation' );
		}
		if ( $errors ) {
			self::stash( 'errors', array_map( 'sanitize_text_field', $errors ) );
			self::redirect( $tab );
		}
		do_action( 'geode/settings_saved', Schema::ID );
		self::redirect( $tab, array( 'geode_saved' => 1 ) );
	}

	/**
	 * Persons of the form, sanitized field by field before they are validated (Persons::clean_list()) and,
	 * if that fails, kept for correction. URLs keep their characters (percent encoding) but lose control
	 * characters; they are validated as absolute http(s) URLs by Persons::clean_list().
	 *
	 * @param array $raw Unslashed geode_persons array.
	 * @return array<int,array<string,mixed>>
	 */
	public static function draft_persons( array $raw ): array {
		$out = array();
		foreach ( array_slice( array_values( $raw ), 0, Persons::MAX + 10 ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$text  = static function ( string $key, bool $multiline = false ) use ( $item ): string {
				$value = isset( $item[ $key ] ) && is_scalar( $item[ $key ] ) ? (string) $item[ $key ] : '';
				return $multiline ? sanitize_textarea_field( $value ) : sanitize_text_field( $value );
			};
			$plain = static function ( string $key, bool $multiline = false ) use ( $item ): string {
				return Settings::sanitize_plain_text( $item[ $key ] ?? '', $multiline );
			};
			$out[] = array(
				'slug'        => sanitize_key( $text( 'slug' ) ),
				'name'        => $text( 'name' ),
				'job_title'   => $text( 'job_title', true ),
				'image'       => $plain( 'image' ),
				'url'         => $plain( 'url' ),
				'description' => $text( 'description', true ),
				'same_as'     => $plain( 'same_as', true ),
				'email'       => $text( 'email' ),
				'founder'     => ! empty( $item['founder'] ),
				'user_id'     => isset( $item['user_id'] ) && is_scalar( $item['user_id'] ) ? absint( $item['user_id'] ) : 0,
			);
		}
		return $out;
	}

	/**
	 * Opening hours of the form, sanitized before they are validated (Hours::clean()): known days only,
	 * "closed" as boolean, at most Hours::MAX_SLOTS time ranges with plain text times.
	 *
	 * @param array $raw Unslashed geode_hours array.
	 * @return array<string,array{closed:bool,slots:array}>
	 */
	public static function draft_hours( array $raw ): array {
		$out = array();
		foreach ( Hours::DAYS as $day ) {
			$item  = isset( $raw[ $day ] ) && is_array( $raw[ $day ] ) ? $raw[ $day ] : array();
			$slots = array();
			foreach ( array_slice( array_values( isset( $item['slots'] ) && is_array( $item['slots'] ) ? $item['slots'] : array() ), 0, Hours::MAX_SLOTS ) as $slot ) {
				$slot    = is_array( $slot ) ? $slot : array();
				$slots[] = array(
					'opens'  => isset( $slot['opens'] ) && is_scalar( $slot['opens'] ) ? sanitize_text_field( (string) $slot['opens'] ) : '',
					'closes' => isset( $slot['closes'] ) && is_scalar( $slot['closes'] ) ? sanitize_text_field( (string) $slot['closes'] ) : '',
				);
			}
			$out[ $day ] = array(
				'closed' => ! empty( $item['closed'] ),
				'slots'  => $slots,
			);
		}
		return $out;
	}

	/**
	 * Additional nodes of the form, sanitized before they are validated (Extra::clean_list()): the scope is
	 * one of Extra::SCOPES, the JSON text loses invalid UTF-8 and control characters (it is decoded and checked
	 * node by node afterwards; invalid JSON is only ever shown back to the same user in a textarea).
	 *
	 * @param array $raw Unslashed geode_extra array.
	 * @return array<int,array{json:string,scope:string}>
	 */
	public static function draft_extra( array $raw ): array {
		$out = array();
		foreach ( array_slice( array_values( $raw ), 0, Extra::MAX + 10 ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$scope = isset( $item['scope'] ) && is_scalar( $item['scope'] ) ? sanitize_key( (string) $item['scope'] ) : 'all';
			$out[] = array(
				'json'  => Settings::sanitize_plain_text( $item['json'] ?? '' ),
				'scope' => in_array( $scope, Extra::SCOPES, true ) ? $scope : 'all',
			);
		}
		return $out;
	}

	public static function handle_detect(): void {
		self::guard();
		check_admin_referer( self::NONCE );
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		if ( 'apply' !== $op ) {
			self::stash( 'detect', Detector::candidates( true ) );
			self::redirect( 'organisation', array( 'geode_view' => 'detect' ) );
		}
		$detected = self::unstash( 'detect', true );
		$keys     = isset( $_POST['geode_keys'] ) && is_array( $_POST['geode_keys'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['geode_keys'] ) ) : array();
		$s        = Entity::settings();
		$defaults = Entity::defaults();
		foreach ( is_array( $detected ) ? (array) $detected['rows'] : array() as $row ) {
			$key = (string) $row['key'];
			$now = $s[ $key ] ?? '';
			if ( empty( $row['fill'] ) || ! in_array( $key, $keys, true ) || ! ( null === $now || '' === $now || array() === $now || $now === ( $defaults[ $key ] ?? '' ) ) ) {
				continue;
			}
			$clean = Schema::clean_entity_value( $key, $row['detected'] );
			if ( ! is_wp_error( $clean ) ) {
				Store::set_setting( Schema::ID, $key, $clean, 'import' );
			}
		}
		self::redirect( 'organisation', array( 'geode_saved' => 1 ) );
	}

	public static function handle_import(): void {
		self::guard();
		check_admin_referer( self::NONCE );
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		if ( 'site_preview' === $op ) {
			$plan = Importer::plan_site();
			if ( is_wp_error( $plan ) ) {
				Admin::flash_error( $plan->get_error_message() );
				self::redirect( 'import' );
			}
			self::stash( 'plan', $plan );
			self::redirect( 'import', array( 'geode_view' => 'plan' ) );
		}
		if ( 'site_apply' === $op ) {
			$plan = self::unstash( 'plan', true );
			if ( ! is_array( $plan ) ) {
				Admin::flash_error( __( 'The preview has expired. Read the home page again.', 'geode' ) );
				self::redirect( 'import' );
			}
			self::stash( 'result', Importer::apply_site( $plan, ! empty( $_POST['geode_overwrite'] ) ) );
			self::redirect( 'import', array( 'geode_view' => 'result' ) );
		}
		if ( 'pages' === $op ) {
			$dry_run = ! empty( $_POST['geode_dry_run'] );
			$result  = Importer::import_pages(
				array(
					'offset'    => isset( $_POST['geode_offset'] ) ? absint( $_POST['geode_offset'] ) : 0,
					'limit'     => isset( $_POST['geode_limit'] ) ? absint( $_POST['geode_limit'] ) : Importer::BATCH,
					'overwrite' => ! empty( $_POST['geode_overwrite'] ),
				),
				$dry_run
			);
			foreach ( $result['items'] as $i => $item ) {
				unset( $result['items'][ $i ]['json'] );
			}
			self::stash( 'pages', $result + array( 'dry_run' => $dry_run ) );
			self::redirect( 'import', array( 'geode_view' => 'pages' ) );
		}
		self::redirect( 'import' );
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                            */
	/* ------------------------------------------------------------------ */

	/** Capability check of every handler; each handler checks the nonce right after it. */
	private static function guard(): void {
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'geode' ), 403 );
		}
	}

	private static function hidden( string $action, array $fields ): void {
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />';
		foreach ( $fields as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" />';
		}
	}

	private static function url( string $tab, array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => Admin::SLUG . '-' . Schema::ID, 'tab' => $tab ), $args ), admin_url( 'admin.php' ) );
	}

	private static function redirect( string $tab, array $args = array() ): void {
		wp_safe_redirect( self::url( in_array( $tab, self::TABS, true ) ? $tab : 'organisation', $args ) );
		exit;
	}

	private static function key( string $what ): string {
		return 'geode_schema_' . $what . '_' . get_current_user_id();
	}

	private static function stash( string $what, $value ): void {
		set_transient( self::key( $what ), $value, 30 * MINUTE_IN_SECONDS );
	}

	private static function unstash( string $what, bool $delete = false ) {
		$value = get_transient( self::key( $what ) );
		if ( $delete ) {
			delete_transient( self::key( $what ) );
		}
		return $value;
	}

	/** A setting value for tables: lists one per line, images as small preview. Escaped. */
	private static function value_html( $value ): string {
		if ( is_array( $value ) ) {
			return implode( '<br />', array_map( 'esc_html', array_map( 'strval', array_filter( $value, 'is_scalar' ) ) ) );
		}
		if ( is_bool( $value ) ) {
			return $value ? '&#10003;' : '';
		}
		$value = (string) $value;
		if ( preg_match( '#^https?://\S+\.(png|jpe?g|gif|webp|svg|avif)(\?\S*)?$#i', $value ) ) {
			return '<img src="' . esc_url( $value ) . '" alt="" style="max-height:40px;max-width:160px;vertical-align:middle" /> <code>' . esc_html( $value ) . '</code>';
		}
		return esc_html( $value );
	}
}
