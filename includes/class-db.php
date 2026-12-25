<?php
/**
 * Custom tables.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class DB {
	public const VERSION = '1.7.0';
	public const TABLES  = array( 'campaigns', 'popups', 'lists', 'list_members', 'customers', 'orders', 'order_items', 'issues', 'usages', 'credit', 'wallet', 'wallet_batches', 'orgs', 'org_credit', 'org_dues', 'org_bills', 'org_events', 'org_consents', 'gifts', 'rewards', 'points', 'spins', 'flags', 'org_quotes', 'messages', 'carts', 'optout', 'log' );

	public static function t( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'smartdeal_' . $name;
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		$t = static fn( string $n ): string => self::t( $n );
		// All DATETIME columns are GMT.
		dbDelta(
			"CREATE TABLE {$t('campaigns')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(190) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'draft',
  kind varchar(30) NOT NULL DEFAULT 'once',
  config longtext NOT NULL,
  coupon_id bigint(20) unsigned NOT NULL DEFAULT 0,
  next_run datetime DEFAULT NULL,
  last_run datetime DEFAULT NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY status_kind (status,kind),
  KEY next_run (next_run)
) $c;
CREATE TABLE {$t('popups')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(190) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'draft',
  priority int(11) NOT NULL DEFAULT 10,
  config longtext NOT NULL,
  views_a bigint(20) unsigned NOT NULL DEFAULT 0,
  views_b bigint(20) unsigned NOT NULL DEFAULT 0,
  claims_a bigint(20) unsigned NOT NULL DEFAULT 0,
  claims_b bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY status (status)
) $c;
CREATE TABLE {$t('lists')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(190) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id)
) $c;
CREATE TABLE {$t('list_members')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  list_id bigint(20) unsigned NOT NULL,
  type varchar(10) NOT NULL,
  value varchar(190) NOT NULL,
  hint varchar(20) NOT NULL DEFAULT '',
  name varchar(190) NOT NULL DEFAULT '',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  mobile varchar(20) NOT NULL DEFAULT '',
  email varchar(190) NOT NULL DEFAULT '',
  amount decimal(26,4) NOT NULL DEFAULT 0,
  last_name varchar(100) NOT NULL DEFAULT '',
  account tinyint(1) NOT NULL DEFAULT 0,
  profile text NOT NULL,
  dept varchar(100) NOT NULL DEFAULT '',
  code varchar(40) NOT NULL DEFAULT '',
  salary_cap decimal(26,4) NOT NULL DEFAULT -1,
  active tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY  (id),
  UNIQUE KEY member (list_id,type,value),
  KEY lookup (type,value),
  KEY mobile (mobile),
  KEY user_id (user_id)
) $c;
CREATE TABLE {$t('customers')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  mobile varchar(20) NOT NULL DEFAULT '',
  email varchar(190) NOT NULL DEFAULT '',
  first_name varchar(100) NOT NULL DEFAULT '',
  last_name varchar(100) NOT NULL DEFAULT '',
  state varchar(60) NOT NULL DEFAULT '',
  city varchar(100) NOT NULL DEFAULT '',
  registered_at datetime DEFAULT NULL,
  birth_date date DEFAULT NULL,
  birth_md smallint(5) unsigned NOT NULL DEFAULT 0,
  consent tinyint(1) NOT NULL DEFAULT 0,
  orders int(10) unsigned NOT NULL DEFAULT 0,
  spent decimal(26,4) NOT NULL DEFAULT 0,
  first_order datetime DEFAULT NULL,
  last_order datetime DEFAULT NULL,
  last_total decimal(26,4) NOT NULL DEFAULT 0,
  blocked tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY user_id (user_id),
  KEY mobile (mobile),
  KEY email (email),
  KEY birth_md (birth_md),
  KEY last_order (last_order)
) $c;
CREATE TABLE {$t('orders')} (
  order_id bigint(20) unsigned NOT NULL,
  customer_id bigint(20) unsigned NOT NULL,
  total decimal(26,4) NOT NULL DEFAULT 0,
  profit decimal(26,4) DEFAULT NULL,
  post varchar(32) NOT NULL DEFAULT '',
  addr varchar(32) NOT NULL DEFAULT '',
  dev varchar(32) NOT NULL DEFAULT '',
  paid_at datetime NOT NULL,
  PRIMARY KEY  (order_id),
  KEY customer_id (customer_id,paid_at),
  KEY post (post),
  KEY addr (addr),
  KEY dev (dev)
) $c;
CREATE TABLE {$t('order_items')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL,
  customer_id bigint(20) unsigned NOT NULL,
  product_id bigint(20) unsigned NOT NULL,
  variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
  qty decimal(12,3) NOT NULL DEFAULT 1,
  PRIMARY KEY  (id),
  KEY order_id (order_id),
  KEY product_id (product_id),
  KEY customer_product (customer_id,product_id)
) $c;
CREATE TABLE {$t('issues')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  campaign_id bigint(20) unsigned NOT NULL,
  dedupe varchar(190) NOT NULL,
  coupon_id bigint(20) unsigned NOT NULL DEFAULT 0,
  code varchar(100) NOT NULL DEFAULT '',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  mobile varchar(20) NOT NULL DEFAULT '',
  email varchar(190) NOT NULL DEFAULT '',
  first_name varchar(100) NOT NULL DEFAULT '',
  last_name varchar(100) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'pending',
  context varchar(190) NOT NULL DEFAULT '',
  clicks int(10) unsigned NOT NULL DEFAULT 0,
  credit decimal(26,4) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  expires_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY dedupe (dedupe),
  KEY campaign_id (campaign_id,status),
  KEY coupon_id (coupon_id),
  KEY code (code),
  KEY user_id (user_id),
  KEY mobile (mobile)
) $c;
CREATE TABLE {$t('usages')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL,
  coupon_id bigint(20) unsigned NOT NULL,
  campaign_id bigint(20) unsigned NOT NULL,
  issue_id bigint(20) unsigned NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  mobile varchar(20) NOT NULL DEFAULT '',
  revenue decimal(26,4) NOT NULL DEFAULT 0,
  discount decimal(26,4) NOT NULL DEFAULT 0,
  used_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY order_coupon (order_id,coupon_id),
  KEY campaign_id (campaign_id,used_at),
  KEY mobile (mobile)
) $c;
CREATE TABLE {$t('credit')} (
  order_id bigint(20) unsigned NOT NULL,
  issue_id bigint(20) unsigned NOT NULL,
  amount decimal(26,4) NOT NULL DEFAULT 0,
  held tinyint(1) NOT NULL DEFAULT 0,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (order_id,issue_id),
  KEY issue_id (issue_id)
) $c;
CREATE TABLE {$t('wallet')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  mobile varchar(20) NOT NULL DEFAULT '',
  amount decimal(26,4) NOT NULL DEFAULT 0,
  type varchar(10) NOT NULL,
  status varchar(10) NOT NULL DEFAULT 'queued',
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  batch_id bigint(20) unsigned NOT NULL DEFAULT 0,
  dedupe varchar(100) NOT NULL,
  note varchar(190) NOT NULL DEFAULT '',
  notify tinyint(1) NOT NULL DEFAULT 0,
  caps varchar(190) NOT NULL DEFAULT '',
  actor bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY dedupe (dedupe),
  KEY user_id (user_id,status),
  KEY mobile (mobile),
  KEY order_id (order_id),
  KEY batch_id (batch_id,status),
  KEY notify (notify)
) $c;
CREATE TABLE {$t('wallet_batches')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uid varchar(20) NOT NULL,
  op varchar(10) NOT NULL,
  short varchar(10) NOT NULL DEFAULT 'zero',
  source varchar(10) NOT NULL DEFAULT 'gift',
  company varchar(190) NOT NULL DEFAULT '',
  list_id bigint(20) unsigned NOT NULL DEFAULT 0,
  org_id bigint(20) unsigned NOT NULL DEFAULT 0,
  note varchar(190) NOT NULL DEFAULT '',
  undo_of bigint(20) unsigned DEFAULT NULL,
  status varchar(10) NOT NULL DEFAULT 'running',
  people int(10) unsigned NOT NULL DEFAULT 0,
  done int(10) unsigned NOT NULL DEFAULT 0,
  skipped int(10) unsigned NOT NULL DEFAULT 0,
  total decimal(26,4) NOT NULL DEFAULT 0,
  own_total decimal(26,4) NOT NULL DEFAULT 0,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uid (uid),
  UNIQUE KEY undo_of (undo_of),
  KEY org_id (org_id)
) $c;
CREATE TABLE {$t('orgs')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uid varchar(12) NOT NULL,
  name varchar(190) NOT NULL DEFAULT '',
  slug varchar(60) NOT NULL,
  status varchar(10) NOT NULL DEFAULT 'active',
  list_id bigint(20) unsigned NOT NULL DEFAULT 0,
  info longtext NOT NULL,
  config longtext NOT NULL,
  share varchar(64) NOT NULL DEFAULT '',
  share_until datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY slug (slug),
  KEY list_id (list_id)
) $c;
CREATE TABLE {$t('org_credit')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  org_id bigint(20) unsigned NOT NULL,
  amount decimal(26,4) NOT NULL DEFAULT 0,
  kind varchar(10) NOT NULL,
  status varchar(10) NOT NULL DEFAULT 'done',
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  batch_id bigint(20) unsigned NOT NULL DEFAULT 0,
  dedupe varchar(100) NOT NULL,
  note varchar(190) NOT NULL DEFAULT '',
  actor bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY dedupe (dedupe),
  KEY org_id (org_id,status,created_at),
  KEY batch_id (batch_id)
) $c;
CREATE TABLE {$t('org_dues')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  org_id bigint(20) unsigned NOT NULL,
  mobile varchar(20) NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  order_id bigint(20) unsigned NOT NULL,
  n smallint(5) unsigned NOT NULL DEFAULT 1,
  parts smallint(5) unsigned NOT NULL DEFAULT 1,
  amount decimal(26,4) NOT NULL DEFAULT 0,
  period char(7) NOT NULL,
  status varchar(10) NOT NULL DEFAULT 'wait',
  bill_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY org_period (org_id,status,period),
  KEY mobile (mobile,status),
  KEY order_id (order_id),
  KEY bill_id (bill_id)
) $c;
CREATE TABLE {$t('org_bills')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  org_id bigint(20) unsigned NOT NULL,
  period char(7) NOT NULL,
  slot bigint(20) unsigned NOT NULL DEFAULT 0,
  number varchar(60) NOT NULL DEFAULT '',
  doc_id varchar(64) NOT NULL DEFAULT '',
  data longtext NOT NULL,
  credit_amount decimal(26,4) NOT NULL DEFAULT 0,
  salary_amount decimal(26,4) NOT NULL DEFAULT 0,
  status varchar(10) NOT NULL DEFAULT 'open',
  due_at datetime DEFAULT NULL,
  paid_at datetime DEFAULT NULL,
  paid_note varchar(190) NOT NULL DEFAULT '',
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY one_live (org_id,period,slot)
) $c;
CREATE TABLE {$t('org_events')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ekey varchar(100) NOT NULL,
  data longtext NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY ekey (ekey)
) $c;
CREATE TABLE {$t('org_consents')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL,
  org_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  mobile varchar(20) NOT NULL DEFAULT '',
  name varchar(190) NOT NULL DEFAULT '',
  method varchar(10) NOT NULL,
  amount decimal(26,4) NOT NULL DEFAULT 0,
  parts smallint(5) unsigned NOT NULL DEFAULT 1,
  words text NOT NULL,
  ip varchar(45) NOT NULL DEFAULT '',
  seal varchar(32) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY order_id (order_id),
  KEY org_id (org_id)
) $c;
CREATE TABLE {$t('gifts')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  code varchar(20) NOT NULL,
  token varchar(40) NOT NULL,
  amount decimal(26,4) NOT NULL DEFAULT 0,
  status varchar(10) NOT NULL DEFAULT 'active',
  source varchar(10) NOT NULL DEFAULT 'shop',
  pack varchar(20) NOT NULL DEFAULT '',
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  buyer_id bigint(20) unsigned NOT NULL DEFAULT 0,
  name varchar(100) NOT NULL DEFAULT '',
  mobile varchar(20) NOT NULL DEFAULT '',
  from_name varchar(80) NOT NULL DEFAULT '',
  occasion varchar(60) NOT NULL DEFAULT '',
  message varchar(220) NOT NULL DEFAULT '',
  notify tinyint(1) NOT NULL DEFAULT 0,
  send_at datetime DEFAULT NULL,
  expires_at datetime DEFAULT NULL,
  used_by bigint(20) unsigned NOT NULL DEFAULT 0,
  used_at datetime DEFAULT NULL,
  batch_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY code (code),
  UNIQUE KEY token (token),
  KEY mobile (mobile,status),
  KEY pack (pack),
  KEY buyer_id (buyer_id),
  KEY notify (notify,status)
) $c;
CREATE TABLE {$t('rewards')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  mobile varchar(20) NOT NULL DEFAULT '',
  base decimal(26,4) NOT NULL DEFAULT 0,
  amount decimal(26,4) NOT NULL DEFAULT 0,
  given decimal(26,4) NOT NULL DEFAULT 0,
  why varchar(190) NOT NULL DEFAULT '',
  status varchar(10) NOT NULL DEFAULT 'wait',
  due_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY order_id (order_id),
  KEY due (status,due_at),
  KEY user_id (user_id)
) $c;
CREATE TABLE {$t('points')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  delta int(11) NOT NULL DEFAULT 0,
  type varchar(10) NOT NULL DEFAULT '',
  dedupe varchar(100) NOT NULL DEFAULT '',
  note varchar(190) NOT NULL DEFAULT '',
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  actor bigint(20) unsigned NOT NULL DEFAULT 0,
  due_at datetime NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY dedupe (dedupe),
  KEY user_due (user_id,due_at),
  KEY order_id (order_id)
) $c;
CREATE TABLE {$t('spins')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  prize varchar(20) NOT NULL DEFAULT '',
  label varchar(60) NOT NULL DEFAULT '',
  type varchar(10) NOT NULL DEFAULT '',
  value decimal(26,4) NOT NULL DEFAULT 0,
  via varchar(10) NOT NULL DEFAULT '',
  code varchar(60) NOT NULL DEFAULT '',
  dedupe varchar(100) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY dedupe (dedupe),
  KEY user_id (user_id,created_at),
  KEY prize (prize)
) $c;
CREATE TABLE {$t('flags')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  fkey varchar(100) NOT NULL,
  kind varchar(12) NOT NULL,
  data longtext NOT NULL,
  status varchar(10) NOT NULL DEFAULT 'new',
  actor bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY fkey (fkey),
  KEY status (status)
) $c;
CREATE TABLE {$t('org_quotes')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  org_id bigint(20) unsigned NOT NULL,
  number varchar(60) NOT NULL DEFAULT '',
  doc_id varchar(64) NOT NULL DEFAULT '',
  data longtext NOT NULL,
  total decimal(26,4) NOT NULL DEFAULT 0,
  status varchar(10) NOT NULL DEFAULT 'ask',
  asked_by bigint(20) unsigned NOT NULL DEFAULT 0,
  approved_by bigint(20) unsigned NOT NULL DEFAULT 0,
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  valid_until datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY org_id (org_id,status),
  KEY order_id (order_id)
) $c;
CREATE TABLE {$t('messages')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  campaign_id bigint(20) unsigned NOT NULL,
  issue_id bigint(20) unsigned NOT NULL,
  channel varchar(10) NOT NULL,
  recipient varchar(190) NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'queued',
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  provider_id varchar(60) NOT NULL DEFAULT '',
  delivery varchar(20) NOT NULL DEFAULT '',
  error varchar(255) NOT NULL DEFAULT '',
  claim varchar(32) NOT NULL DEFAULT '',
  due_at datetime NOT NULL,
  sent_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY issue_channel (issue_id,channel),
  KEY status_due (status,due_at),
  KEY campaign_id (campaign_id,status),
  KEY claim (claim)
) $c;
CREATE TABLE {$t('carts')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  session_key varchar(100) NOT NULL,
  token varchar(40) NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  mobile varchar(20) NOT NULL DEFAULT '',
  email varchar(190) NOT NULL DEFAULT '',
  first_name varchar(100) NOT NULL DEFAULT '',
  last_name varchar(100) NOT NULL DEFAULT '',
  items longtext NOT NULL,
  total decimal(26,4) NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'open',
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY session_key (session_key),
  KEY token (token),
  KEY status_updated (status,updated_at)
) $c;
CREATE TABLE {$t('optout')} (
  contact varchar(190) NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (contact)
) $c;
CREATE TABLE {$t('log')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  actor bigint(20) unsigned NOT NULL DEFAULT 0,
  object varchar(20) NOT NULL DEFAULT '',
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  action varchar(40) NOT NULL DEFAULT '',
  note varchar(500) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY object (object,object_id),
  KEY created_at (created_at)
) $c;"
		);
		update_option( 'smartdeal_db', self::VERSION );
		if ( false === get_option( 'smartdeal_sync', false ) ) {
			update_option( 'smartdeal_sync', array( 'stage' => 'users', 'cursor' => 0 ), false );
		}
	}

	/** Append an audit-log line. */
	public static function log( string $object, int $id, string $action, string $note = '' ): void {
		global $wpdb;
		$wpdb->insert(
			self::t( 'log' ),
			array(
				'created_at' => Util::now(),
				'actor'      => get_current_user_id(),
				'object'     => $object,
				'object_id'  => $id,
				'action'     => $action,
				'note'       => mb_substr( $note, 0, 490 ),
			)
		);
	}
}
