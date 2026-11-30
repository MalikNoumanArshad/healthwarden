<?php
/**
 * Issues list table.
 *
 * @package SitePulse
 */

namespace SitePulse\Admin;

use SitePulse\Issues;
use SitePulse\Reports;
use SitePulse\Scanner;
use SitePulse\Security;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Searchable, filterable, sortable, paginated issue list with bulk actions.
 */
final class Issues_List_Table extends \WP_List_Table {

	/**
	 * Max issues rechecked in one bulk request (each may make HTTP requests).
	 */
	private const BULK_RECHECK_LIMIT = 20;

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'issue',
				'plural'   => 'issues',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Current filter value from the request.
	 *
	 * @param string $key Query key.
	 * @return string
	 */
	private function filter( string $key ): string {
		return isset( $_REQUEST[ $key ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filters.
	}

	/**
	 * Columns.
	 *
	 * @return array<string,string>
	 */
	public function get_columns(): array {
		return array(
			'cb'             => '<input type="checkbox" />',
			'severity'       => __( 'Severity', 'sitepulse-health-monitor' ),
			'title'          => __( 'Issue', 'sitepulse-health-monitor' ),
			'scanner'        => __( 'Category', 'sitepulse-health-monitor' ),
			'source'         => __( 'Source', 'sitepulse-health-monitor' ),
			'status'         => __( 'Status', 'sitepulse-health-monitor' ),
			'first_detected' => __( 'Detected', 'sitepulse-health-monitor' ),
			'last_checked'   => __( 'Last checked', 'sitepulse-health-monitor' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array<string,array{0:string,1:bool}>
	 */
	protected function get_sortable_columns(): array {
		return array(
			'severity'       => array( 'severity', true ),
			'title'          => array( 'title', false ),
			'scanner'        => array( 'scanner', false ),
			'status'         => array( 'status', false ),
			'first_detected' => array( 'first_detected', true ),
			'last_checked'   => array( 'last_checked', true ),
		);
	}

	/**
	 * Bulk actions.
	 *
	 * @return array<string,string>
	 */
	protected function get_bulk_actions(): array {
		return array(
			'mark_open'        => __( 'Mark as open', 'sitepulse-health-monitor' ),
			'mark_in_progress' => __( 'Mark as in progress', 'sitepulse-health-monitor' ),
			'mark_resolved'    => __( 'Mark as resolved', 'sitepulse-health-monitor' ),
			'mark_ignored'     => __( 'Ignore', 'sitepulse-health-monitor' ),
			/* translators: %d: max number of issues */
			'recheck'          => sprintf( __( 'Recheck (up to %d)', 'sitepulse-health-monitor' ), self::BULK_RECHECK_LIMIT ),
		);
	}

	/**
	 * Status views (All | Open | …).
	 *
	 * @return array<string,string>
	 */
	protected function get_views(): array {
		$summary = Issues::summary();
		$current = $this->filter( 'status' );
		$current = '' === $current ? 'active' : $current;
		$base    = admin_url( 'admin.php?page=' . Admin::PAGES['issues'] );
		$views   = array(
			'active' => array( __( 'Needs attention', 'sitepulse-health-monitor' ), $summary['open'] + $summary['in_progress'] ),
		);
		foreach ( Issues::status_labels() as $key => $label ) {
			$views[ $key ] = array( $label, $summary[ $key ] );
		}
		$views['all'] = array( __( 'All', 'sitepulse-health-monitor' ), array_sum( array_intersect_key( $summary, array_flip( Issues::STATUSES ) ) ) );

		$out = array();
		foreach ( $views as $key => $view ) {
			$out[ $key ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%s)</span></a>',
				esc_url( add_query_arg( 'status', $key, $base ) ),
				$current === $key ? ' class="current" aria-current="page"' : '',
				esc_html( $view[0] ),
				esc_html( number_format_i18n( $view[1] ) )
			);
		}
		return $out;
	}

	/**
	 * Filters above the table.
	 *
	 * @param string $which top|bottom.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		$severity = $this->filter( 'severity' );
		$scanner  = $this->filter( 'scanner' );
		echo '<div class="alignleft actions">';
		echo '<label class="screen-reader-text" for="sitepulse-filter-severity">' . esc_html__( 'Filter by severity', 'sitepulse-health-monitor' ) . '</label>';
		echo '<select name="severity" id="sitepulse-filter-severity"><option value="">' . esc_html__( 'All severities', 'sitepulse-health-monitor' ) . '</option>';
		foreach ( Issues::severity_labels() as $key => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $severity, $key, false ), esc_html( $label ) );
		}
		echo '</select>';
		echo '<label class="screen-reader-text" for="sitepulse-filter-scanner">' . esc_html__( 'Filter by category', 'sitepulse-health-monitor' ) . '</label>';
		echo '<select name="scanner" id="sitepulse-filter-scanner"><option value="">' . esc_html__( 'All categories', 'sitepulse-health-monitor' ) . '</option>';
		foreach ( Issues::category_labels() as $key => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $scanner, $key, false ), esc_html( $label ) );
		}
		echo '</select>';
		submit_button( __( 'Filter', 'sitepulse-health-monitor' ), '', 'filter_action', false );
		echo '</div>';
	}

	/**
	 * Load the rows.
	 */
	public function prepare_items(): void {
		$per_page = $this->get_items_per_page( 'sitepulse_issues_per_page', 20 );
		$status   = $this->filter( 'status' );
		$status   = '' === $status ? 'active' : ( 'all' === $status ? '' : $status );
		$orderby  = $this->filter( 'orderby' );
		$result   = Issues::query(
			array(
				'status'   => $status,
				'severity' => $this->filter( 'severity' ),
				'scanner'  => $this->filter( 'scanner' ),
				'search'   => $this->filter( 's' ),
				'orderby'  => '' === $orderby ? 'severity' : $orderby,
				'order'    => '' === $this->filter( 'order' ) ? 'desc' : $this->filter( 'order' ),
				'per_page' => $per_page,
				'page'     => $this->get_pagenum(),
			)
		);
		$this->items = $result['rows'];
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $result['total'] / $per_page ),
			)
		);
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'title' );
	}

	/**
	 * Handle bulk actions (runs on load-{page}, before output) then redirect (PRG).
	 */
	public function process_bulk_action(): void {
		$action = $this->current_action();
		if ( ! $action || ! array_key_exists( $action, $this->get_bulk_actions() ) ) {
			return;
		}
		if ( ! Security::current_user_can() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'sitepulse-health-monitor' ), 403 );
		}
		check_admin_referer( 'bulk-issues' );

		$ids = isset( $_REQUEST['issue'] ) ? array_map( 'absint', (array) wp_unslash( $_REQUEST['issue'] ) ) : array();
		$ids = array_values( array_filter( $ids ) );
		$n   = 0;

		if ( 'recheck' === $action ) {
			foreach ( array_slice( $ids, 0, self::BULK_RECHECK_LIMIT ) as $id ) {
				Scanner::instance()->recheck_issue( $id );
				++$n;
			}
			$notice = 'rechecked';
		} else {
			$n      = Issues::set_status( $ids, substr( $action, 5 ), get_current_user_id() );
			$notice = 'status_updated';
		}

		$back = remove_query_arg( array( 'action', 'action2', 'issue', '_wpnonce', '_wp_http_referer', 'sitepulse_notice', 'n' ), wp_get_referer() ?: admin_url( 'admin.php?page=' . Admin::PAGES['issues'] ) );
		wp_safe_redirect(
			add_query_arg(
				array(
					'sitepulse_notice' => $notice,
					'n'                => $n,
				),
				$back
			)
		);
		exit;
	}

	/**
	 * Checkbox column.
	 *
	 * @param object $item Issue.
	 * @return string
	 */
	protected function column_cb( $item ): string {
		return sprintf(
			'<label class="screen-reader-text" for="sp-issue-%1$d">%2$s</label><input type="checkbox" id="sp-issue-%1$d" name="issue[]" value="%1$d" />',
			(int) $item->id,
			/* translators: %s: issue title */
			esc_html( sprintf( __( 'Select %s', 'sitepulse-health-monitor' ), $item->title ) )
		);
	}

	/**
	 * Severity column.
	 *
	 * @param object $item Issue.
	 * @return string
	 */
	protected function column_severity( $item ): string {
		return View_Helpers::severity_badge( (string) $item->severity );
	}

	/**
	 * Title column with row actions.
	 *
	 * @param object $item Issue.
	 * @return string
	 */
	protected function column_title( $item ): string {
		$detail = add_query_arg(
			array(
				'page'  => Admin::PAGES['issues'],
				'issue' => (int) $item->id,
			),
			admin_url( 'admin.php' )
		);
		$out    = '<strong><a class="row-title" href="' . esc_url( $detail ) . '">' . esc_html( $item->title ) . '</a></strong>';
		if ( $item->affected_url ) {
			$out .= '<div class="sp-url">' . esc_html( $item->affected_url ) . '</div>';
		}
		$actions = array(
			'view'    => '<a href="' . esc_url( $detail ) . '">' . esc_html__( 'View details', 'sitepulse-health-monitor' ) . '</a>',
			'recheck' => '<button type="button" class="button-link sp-recheck" data-issue="' . (int) $item->id . '">' . esc_html__( 'Recheck', 'sitepulse-health-monitor' ) . '</button>',
		);
		$fix = View_Helpers::primary_fix_link( $item );
		if ( $fix ) {
			$actions['fix'] = '<a href="' . esc_url( $fix['url'] ) . '">' . esc_html( $fix['label'] ) . '</a>';
		}
		return $out . $this->row_actions( $actions ) . '<div class="sp-recheck-result" aria-live="polite"></div>';
	}

	/**
	 * Category column.
	 *
	 * @param object $item Issue.
	 * @return string
	 */
	protected function column_scanner( $item ): string {
		$labels = Issues::category_labels();
		return esc_html( $labels[ $item->scanner ] ?? $item->scanner );
	}

	/**
	 * Source column.
	 *
	 * @param object $item Issue.
	 * @return string
	 */
	protected function column_source( $item ): string {
		return View_Helpers::source_html( $item );
	}

	/**
	 * Status column.
	 *
	 * @param object $item Issue.
	 * @return string
	 */
	protected function column_status( $item ): string {
		return View_Helpers::status_badge( (string) $item->status );
	}

	/**
	 * Detected column.
	 *
	 * @param object $item Issue.
	 * @return string
	 */
	protected function column_first_detected( $item ): string {
		return '<span title="' . esc_attr( Reports::format_date( $item->first_detected ) ) . '">' . esc_html( Reports::human_ago( $item->first_detected ) ) . '</span>';
	}

	/**
	 * Last checked column.
	 *
	 * @param object $item Issue.
	 * @return string
	 */
	protected function column_last_checked( $item ): string {
		return '<span class="sp-last-checked" title="' . esc_attr( Reports::format_date( $item->last_checked ) ) . '">' . esc_html( Reports::human_ago( $item->last_checked ) ) . '</span>';
	}

	/**
	 * Empty state.
	 */
	public function no_items(): void {
		$filtered = '' !== $this->filter( 's' ) || '' !== $this->filter( 'severity' ) || '' !== $this->filter( 'scanner' );
		if ( $filtered ) {
			esc_html_e( 'No issues match your filters.', 'sitepulse-health-monitor' );
			return;
		}
		if ( ! Scanner::instance()->recent_scans( 1, 'completed' ) ) {
			esc_html_e( 'No scan has completed yet. Run a scan from the SitePulse dashboard to find issues.', 'sitepulse-health-monitor' );
			return;
		}
		esc_html_e( 'Nothing here. 🎉 No issues with this status.', 'sitepulse-health-monitor' );
	}
}
