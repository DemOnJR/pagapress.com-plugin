<?php
/**
 * Withdrawals in WordPress's personal data export. They are kept when erasing is asked for: they prove a legal right.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Withdrawal;

defined( 'ABSPATH' ) || exit;

final class Privacy {

	public function hooks(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
	}

	public function register_exporter( $exporters ): array {
		$exporters                         = (array) $exporters;
		$exporters['pagapress-withdrawal'] = array( 'exporter_friendly_name' => __( 'Paga withdrawals', 'paga' ), 'callback' => array( $this, 'export' ) );
		return $exporters;
	}

	public function register_eraser( $erasers ): array {
		$erasers                         = (array) $erasers;
		$erasers['pagapress-withdrawal'] = array( 'eraser_friendly_name' => __( 'Paga withdrawals', 'paga' ), 'callback' => array( $this, 'erase' ) );
		return $erasers;
	}

	public function export( $email, $page = 1 ): array {
		$rows = Requests::of_email( (string) $email, (int) $page );
		$data = array();
		foreach ( $rows as $r ) {
			$data[] = array(
				'group_id'    => 'pagapress-withdrawals',
				'group_label' => __( 'Withdrawals from contracts', 'paga' ),
				'item_id'     => 'pagapress-withdrawal-' . $r['id'],
				'data'        => array_map( static function ( $row ) { return array( 'name' => $row[0], 'value' => $row[1] ); }, Mail::rows( $r ) ),
			);
		}
		return array( 'data' => $data, 'done' => count( $rows ) < 100 );
	}

	public function erase( $email, $page = 1 ): array {
		$kept = (bool) Requests::of_email( (string) $email, 1, 1 );
		return array(
			'items_removed'  => false,
			'items_retained' => $kept,
			'messages'       => $kept ? array( __( 'Withdrawals from contracts were kept, because they prove what the customer asked for. To erase one, mark it as done and delete it on Paga > Withdrawals.', 'paga' ) ) : array(),
			'done'           => true,
		);
	}
}
