<?php
declare(strict_types=1);
namespace Reals\Database;

/**
 * Databázové schéma. Všechna data a časy se ukládají v UTC,
 * slot ve frontě (time_of_day) je v časové zóně webu.
 */
final class Schema {
    public static function table(string $name): string {
        global $wpdb;
        return $wpdb->prefix . 'reals_' . $name;
    }

    public static function install(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $c  = $wpdb->get_charset_collate();
        $a  = self::table('accounts');
        $j  = self::table('jobs');
        $l  = self::table('logs');
        $s  = self::table('slots');

        // Pozor: dbDelta je citlivá na formát (dvě mezery za PRIMARY KEY, každé pole na vlastním řádku).
        dbDelta("CREATE TABLE $a (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  network varchar(20) NOT NULL,
  external_id varchar(64) NOT NULL,
  label varchar(190) NOT NULL,
  access_token_enc text NOT NULL,
  refresh_token_enc text NULL,
  expires_at datetime NULL,
  scopes text NULL,
  meta text NULL,
  status varchar(20) NOT NULL DEFAULT 'active',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uq_net_ext (network,external_id)
) $c;");

        dbDelta("CREATE TABLE $j (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  post_id bigint(20) unsigned NOT NULL,
  account_id bigint(20) unsigned NOT NULL,
  format varchar(20) NOT NULL,
  cycle smallint(5) unsigned NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'pending',
  scheduled_at datetime NOT NULL,
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  poll_attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  container_id varchar(128) NULL,
  remote_id varchar(128) NULL,
  remote_url varchar(512) NULL,
  caption mediumtext NULL,
  payload longtext NULL,
  as_action_id bigint(20) unsigned NULL,
  last_error_code varchar(64) NULL,
  last_error_msg text NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uq_idempotent (post_id,account_id,format,cycle),
  KEY idx_status_sched (status,scheduled_at),
  KEY idx_post (post_id)
) $c;");

        dbDelta("CREATE TABLE $l (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  job_id bigint(20) unsigned NOT NULL DEFAULT 0,
  level varchar(10) NOT NULL,
  http_code smallint(5) unsigned NULL,
  api_code varchar(64) NULL,
  message text NOT NULL,
  context longtext NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY idx_job (job_id),
  KEY idx_created (created_at)
) $c;");

        // Pevné denní sloty: „každý den (nebo vybrané dny) v daný čas“.
        // weekdays = bitová maska (Po=1, Út=2, St=4, Čt=8, Pá=16, So=32, Ne=64; 127 = každý den).
        // account_id = 0 → platí pro všechny účty.
        dbDelta("CREATE TABLE $s (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  account_id bigint(20) unsigned NOT NULL DEFAULT 0,
  weekdays tinyint(3) unsigned NOT NULL DEFAULT 127,
  time_of_day char(5) NOT NULL,
  active tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY  (id),
  KEY idx_active (active,account_id)
) $c;");

        update_option('reals_db_version', REALS_DB_VERSION, false);
    }
}
