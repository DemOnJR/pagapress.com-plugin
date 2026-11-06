<?php
/**
 * Custom tables (dbDelta format). Money = DECIMAL(19,4) + currency, datetimes in UTC.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Affiliates;

defined( 'ABSPATH' ) || exit;

final class Schema {

	const TABLES = array( 'affiliates', 'groups', 'rules', 'visits', 'stats_daily', 'referrals', 'referral_lines', 'adjustments', 'payout_batches', 'payouts' );

	public static function table( string $prefix, string $name ): string {
		return $prefix . 'pagapress_aff_' . $name;
	}

	public static function tables( string $prefix, string $collate ): array {
		$t = static function ( $n ) use ( $prefix ) {
			return self::table( $prefix, $n );
		};
		$sql   = array();
		$sql[] = "CREATE TABLE {$t('affiliates')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  slug varchar(64) NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'pending',
  group_id bigint(20) unsigned NOT NULL DEFAULT 0,
  rate_type varchar(10) NOT NULL DEFAULT '',
  rate decimal(19,4) NULL DEFAULT NULL,
  payout_method varchar(20) NOT NULL DEFAULT 'paypal',
  payout_email varchar(190) NOT NULL DEFAULT '',
  website varchar(255) NOT NULL DEFAULT '',
  promotion text NULL,
  terms_version varchar(20) NOT NULL DEFAULT '',
  terms_accepted_at datetime NULL DEFAULT NULL,
  notes text NULL,
  created_at datetime NULL DEFAULT NULL,
  updated_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY user_id (user_id),
  UNIQUE KEY slug (slug),
  KEY status (status),
  KEY group_id (group_id)
) $collate;";
		$sql[] = "CREATE TABLE {$t('groups')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(100) NOT NULL DEFAULT '',
  rate_type varchar(10) NOT NULL DEFAULT 'percent',
  rate decimal(19,4) NULL DEFAULT NULL,
  hold_days int(11) NULL DEFAULT NULL,
  PRIMARY KEY  (id)
) $collate;";
		$sql[] = "CREATE TABLE {$t('rules')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  scope varchar(20) NOT NULL DEFAULT 'global',
  affiliate_id bigint(20) unsigned NOT NULL DEFAULT 0,
  group_id bigint(20) unsigned NOT NULL DEFAULT 0,
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  rate_type varchar(10) NOT NULL DEFAULT 'percent',
  rate decimal(19,4) NOT NULL DEFAULT 0,
  exclude tinyint(1) NOT NULL DEFAULT 0,
  applies_to varchar(20) NOT NULL DEFAULT 'all',
  priority int(11) NOT NULL DEFAULT 0,
  active tinyint(1) NOT NULL DEFAULT 1,
  created_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY scope_aff_obj (scope,affiliate_id,object_id),
  KEY scope_group (scope,group_id)
) $collate;";
		$sql[] = "CREATE TABLE {$t('visits')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  affiliate_id bigint(20) unsigned NOT NULL,
  landing_url varchar(2048) NOT NULL DEFAULT '',
  referrer_host varchar(190) NOT NULL DEFAULT '',
  campaign varchar(100) NOT NULL DEFAULT '',
  sub_id varchar(100) NOT NULL DEFAULT '',
  medium varchar(10) NOT NULL DEFAULT 'js',
  ip_hash char(64) NOT NULL DEFAULT '',
  ua_hash char(64) NOT NULL DEFAULT '',
  converted_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY affiliate_created (affiliate_id,created_at),
  KEY converted_order_id (converted_order_id),
  KEY created_at (created_at)
) $collate;";
		$sql[] = "CREATE TABLE {$t('stats_daily')} (
  affiliate_id bigint(20) unsigned NOT NULL,
  day date NOT NULL,
  visits int(11) unsigned NOT NULL DEFAULT 0,
  conversions int(11) unsigned NOT NULL DEFAULT 0,
  revenue decimal(19,4) NOT NULL DEFAULT 0,
  commission decimal(19,4) NOT NULL DEFAULT 0,
  PRIMARY KEY  (affiliate_id,day),
  KEY day (day)
) $collate;";
		$sql[] = "CREATE TABLE {$t('referrals')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  affiliate_id bigint(20) unsigned NOT NULL,
  order_id bigint(20) unsigned NOT NULL,
  parent_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  visit_id bigint(20) unsigned NOT NULL DEFAULT 0,
  medium varchar(20) NOT NULL DEFAULT 'link',
  coupon_code varchar(100) NOT NULL DEFAULT '',
  base_amount decimal(19,4) NOT NULL DEFAULT 0,
  original_amount decimal(19,4) NOT NULL DEFAULT 0,
  amount decimal(19,4) NOT NULL DEFAULT 0,
  order_total decimal(19,4) NOT NULL DEFAULT 0,
  currency char(3) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'pending',
  flags varchar(255) NOT NULL DEFAULT '',
  hold_until datetime NULL DEFAULT NULL,
  approved_at datetime NULL DEFAULT NULL,
  paid_at datetime NULL DEFAULT NULL,
  payout_id bigint(20) unsigned NOT NULL DEFAULT 0,
  rule_snapshot longtext NULL,
  created_at datetime NOT NULL,
  updated_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY order_affiliate (order_id,affiliate_id),
  KEY status_hold (status,hold_until),
  KEY affiliate_status (affiliate_id,status),
  KEY payout_id (payout_id),
  KEY created_at (created_at)
) $collate;";
		$sql[] = "CREATE TABLE {$t('referral_lines')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  referral_id bigint(20) unsigned NOT NULL,
  order_item_id bigint(20) unsigned NOT NULL DEFAULT 0,
  product_id bigint(20) unsigned NOT NULL DEFAULT 0,
  qty decimal(19,4) NOT NULL DEFAULT 0,
  base_amount decimal(19,4) NOT NULL DEFAULT 0,
  scope varchar(20) NOT NULL DEFAULT '',
  rule_id varchar(32) NOT NULL DEFAULT '',
  rate_type varchar(10) NOT NULL DEFAULT '',
  rate decimal(19,4) NOT NULL DEFAULT 0,
  commission_amount decimal(19,4) NOT NULL DEFAULT 0,
  reversed_amount decimal(19,4) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY referral_id (referral_id)
) $collate;";
		$sql[] = "CREATE TABLE {$t('adjustments')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  referral_id bigint(20) unsigned NOT NULL DEFAULT 0,
  affiliate_id bigint(20) unsigned NOT NULL,
  type varchar(20) NOT NULL,
  amount decimal(19,4) NOT NULL DEFAULT 0,
  currency char(3) NOT NULL DEFAULT '',
  wc_refund_id bigint(20) unsigned NULL DEFAULT NULL,
  payout_id bigint(20) unsigned NOT NULL DEFAULT 0,
  note varchar(255) NOT NULL DEFAULT '',
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY refund_referral (wc_refund_id,referral_id),
  KEY affiliate_payout (affiliate_id,payout_id),
  KEY referral_id (referral_id)
) $collate;";
		$sql[] = "CREATE TABLE {$t('payout_batches')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  method varchar(20) NOT NULL DEFAULT 'paypal',
  status varchar(20) NOT NULL DEFAULT 'draft',
  total decimal(19,4) NOT NULL DEFAULT 0,
  currency char(3) NOT NULL DEFAULT '',
  payouts int(11) unsigned NOT NULL DEFAULT 0,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  completed_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY status (status)
) $collate;";
		$sql[] = "CREATE TABLE {$t('payouts')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  batch_id bigint(20) unsigned NOT NULL,
  affiliate_id bigint(20) unsigned NOT NULL,
  amount decimal(19,4) NOT NULL DEFAULT 0,
  currency char(3) NOT NULL DEFAULT '',
  method varchar(20) NOT NULL DEFAULT 'paypal',
  email varchar(190) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'queued',
  provider_ref varchar(100) NOT NULL DEFAULT '',
  error varchar(255) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  paid_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY batch_affiliate (batch_id,affiliate_id),
  KEY affiliate_id (affiliate_id)
) $collate;";
		return $sql;
	}
}
