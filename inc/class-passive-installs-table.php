<?php
/**
 * Passive Installs Database Table
 *
 * Handles the custom database table for storing passive install tracking data
 * captured from update check requests.
 *
 * @package WP_Update_Server_Plugin
 */

namespace WP_Update_Server_Plugin;

class Passive_Installs_Table {

	/**
	 * Table name (without prefix).
	 *
	 * @var string
	 */
	const TABLE_NAME = 'wu_passive_installs';
	const SCHEMA_VERSION = '1.1.0';
	const SCHEMA_VERSION_OPTION = 'wu_passive_installs_schema_version';

	/**
	 * Auto-purge records older than this many months.
	 *
	 * @var int
	 */
	const PURGE_MONTHS = 12;

	/**
	 * Constructor.
	 */
	public function __construct() {

		add_action('admin_init', [$this, 'maybe_create_table']);
	}

	/**
	 * Get the full table name with prefix.
	 *
	 * @return string
	 */
	public static function get_table_name(): string {

		global $wpdb;

		return $wpdb->prefix . self::TABLE_NAME;
	}

	/**
	 * Create the table if it doesn't exist.
	 *
	 * @return void
	 */
	public function maybe_create_table(): void {
		if (self::SCHEMA_VERSION === (string) get_option(self::SCHEMA_VERSION_OPTION, '')) {
			return;
		}

		global $wpdb;

		$table_name      = self::get_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$table_exists = $wpdb->get_var(
			$wpdb->prepare(
				'SHOW TABLES LIKE %s',
				$table_name
			)
		);

		if ($table_exists === $table_name && '' === (string) $wpdb->last_error) {
			if ($this->add_access_columns($table_name)) {
				update_option(self::SCHEMA_VERSION_OPTION, self::SCHEMA_VERSION, false);
			}
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			site_url VARCHAR(255) NOT NULL,
			ip_address VARCHAR(45) NOT NULL,
			domain VARCHAR(255) DEFAULT NULL,
			wp_version VARCHAR(20) DEFAULT NULL,
			slug_requested VARCHAR(100) NOT NULL,
			is_authenticated TINYINT(1) NOT NULL DEFAULT 0,
			user_id BIGINT UNSIGNED DEFAULT NULL,
			has_access TINYINT(1) DEFAULT NULL,
			installed_version VARCHAR(30) DEFAULT NULL,
			core_version VARCHAR(30) DEFAULT NULL,
			user_agent TEXT DEFAULT NULL,
			first_seen DATETIME NOT NULL,
			last_seen DATETIME NOT NULL,
			check_count INT UNSIGNED NOT NULL DEFAULT 1,
			PRIMARY KEY (id),
			UNIQUE KEY site_url_slug (site_url(191), slug_requested),
			KEY domain (domain(191)),
			KEY last_seen (last_seen),
			KEY is_authenticated (is_authenticated),
			KEY slug_requested (slug_requested)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta($sql);
		$schema_error = (string) $wpdb->last_error;
		$table_exists = $wpdb->get_var(
			$wpdb->prepare('SHOW TABLES LIKE %s', $table_name)
		);

		if ('' === $schema_error && '' === (string) $wpdb->last_error && $table_exists === $table_name) {
			update_option(self::SCHEMA_VERSION_OPTION, self::SCHEMA_VERSION, false);
		}
	}

	/**
	 * Add the account and version columns introduced in schema 1.1.0.
	 *
	 * @param string $table_name The full table name.
	 * @return bool Whether all the columns exist afterwards.
	 */
	private function add_access_columns(string $table_name): bool {

		global $wpdb;

		$columns = [
			'user_id'           => 'BIGINT UNSIGNED DEFAULT NULL',
			'has_access'        => 'TINYINT(1) DEFAULT NULL',
			'installed_version' => 'VARCHAR(30) DEFAULT NULL',
			'core_version'      => 'VARCHAR(30) DEFAULT NULL',
		];

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$existing = wp_list_pluck((array) $wpdb->get_results("SHOW COLUMNS FROM {$table_name}"), 'Field');
		$missing  = array_diff_key($columns, array_flip($existing));

		if (empty($missing)) {
			return true;
		}

		$clauses = [];

		foreach ($missing as $column => $definition) {
			$clauses[] = "ADD COLUMN {$column} {$definition}";
		}

		return false !== $wpdb->query("ALTER TABLE {$table_name} " . implode(', ', $clauses));
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Upsert a passive install record.
	 *
	 * On first encounter, inserts a new row. On subsequent checks from the same
	 * (site_url, slug_requested) pair, updates last_seen and increments check_count.
	 *
	 * @param string $site_url       The site URL parsed from User-Agent or empty string.
	 * @param string $ip_address     The requesting IP address.
	 * @param string $slug_requested The plugin/addon slug being checked.
	 * @param bool   $is_authenticated Whether the request carried a valid OAuth token.
	 * @param string $wp_version     WordPress version parsed from User-Agent.
	 * @param string $user_agent     Raw User-Agent header value.
	 * @param array  $access         Optional account details: user_id (int), has_access (bool|null),
	 *                               installed_version (string) and core_version (string).
	 * @return int|false Inserted/updated row ID, or false on failure.
	 */
	public static function upsert(
		string $site_url,
		string $ip_address,
		string $slug_requested,
		bool $is_authenticated,
		string $wp_version = '',
		string $user_agent = '',
		array $access = []
	) {
		global $wpdb;

		$table_name = self::get_table_name();
		$now        = current_time('mysql');
		$has_access = $access['has_access'] ?? null;

		// Attempt INSERT first; on duplicate key update counters.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table_name}
					(site_url, ip_address, domain, wp_version, slug_requested, is_authenticated, user_id, has_access, installed_version, core_version, user_agent, first_seen, last_seen, check_count)
				VALUES
					(%s, %s, NULL, %s, %s, %d, NULLIF(%d, 0), NULLIF(%d, -1), NULLIF(%s, ''), NULLIF(%s, ''), %s, %s, %s, 1)
				ON DUPLICATE KEY UPDATE
					last_seen = VALUES(last_seen),
					check_count = check_count + 1,
					domain = IF(ip_address = VALUES(ip_address), domain, NULL),
					ip_address = VALUES(ip_address),
					has_access = IF(VALUES(user_id) IS NULL, has_access, VALUES(has_access)),
					user_id = COALESCE(VALUES(user_id), user_id),
					installed_version = COALESCE(VALUES(installed_version), installed_version),
					core_version = COALESCE(VALUES(core_version), core_version),
					is_authenticated = GREATEST(is_authenticated, VALUES(is_authenticated)),
					user_agent = COALESCE(VALUES(user_agent), user_agent),
					wp_version = COALESCE(NULLIF(VALUES(wp_version), ''), wp_version)",
				$site_url,
				$ip_address,
				$wp_version ?: null,
				$slug_requested,
				$is_authenticated ? 1 : 0,
				(int) ($access['user_id'] ?? 0),
				null === $has_access ? -1 : (int) $has_access,
				(string) ($access['installed_version'] ?? ''),
				(string) ($access['core_version'] ?? ''),
				$user_agent ?: null,
				$now,
				$now
			)
		);

		if (false === $result) {
			return false;
		}

		// For INSERT: insert_id is the new row. For UPDATE: insert_id is 0 on some MySQL
		// versions; fetch the actual row id.
		if ($wpdb->insert_id > 0) {
			return $wpdb->insert_id;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table_name} WHERE site_url = %s AND slug_requested = %s LIMIT 1",
				$site_url,
				$slug_requested
			)
		);
	}

	/**
	 * Update the domain field for a row identified by IP address (used by DNS backfill cron).
	 *
	 * @param string $ip_address The IP address to look up.
	 * @param string $domain     The resolved domain name.
	 * @return int Number of rows updated.
	 */
	public static function update_domain_by_ip(string $ip_address, string $domain): int {

		global $wpdb;

		return (int) $wpdb->update(
			self::get_table_name(),
			['domain' => $domain],
			['ip_address' => $ip_address],
			['%s'],
			['%s']
		);
	}

	/**
	 * Get IPs that have no domain resolved yet (for DNS backfill).
	 *
	 * @param int $limit Maximum number of IPs to return.
	 * @return string[] List of distinct IP addresses.
	 */
	public static function get_ips_without_domain(int $limit = 200): array {

		global $wpdb;

		$table_name = self::get_table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$results = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT ip_address FROM {$table_name} WHERE domain IS NULL LIMIT %d",
				$limit
			)
		);

		return $results ?: [];
	}

	/**
	 * Get unique install count (distinct site_url values).
	 *
	 * @param int|null $days Optional look-back window in days.
	 * @return int
	 */
	public static function get_unique_install_count(?int $days = null): int {

		global $wpdb;

		$table_name = self::get_table_name();
		$where      = '';

		if ($days !== null) {
			$where = $wpdb->prepare(
				' WHERE last_seen >= DATE_SUB(NOW(), INTERVAL %d DAY)',
				$days
			);
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var("SELECT COUNT(DISTINCT site_url) FROM {$table_name}{$where}");
	}

	/**
	 * Get unique install count for authenticated installs only.
	 *
	 * @param int|null $days Optional look-back window in days.
	 * @return int
	 */
	public static function get_authenticated_install_count(?int $days = null): int {

		global $wpdb;

		$table_name = self::get_table_name();
		$where      = 'WHERE is_authenticated = 1';

		if ($days !== null) {
			$where .= $wpdb->prepare(
				' AND last_seen >= DATE_SUB(NOW(), INTERVAL %d DAY)',
				$days
			);
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var("SELECT COUNT(DISTINCT site_url) FROM {$table_name} {$where}");
	}

	/**
	 * Get networks running add-ons that no connected account has access to.
	 *
	 * Only sites whose core plugin reports its version are included. Older
	 * versions never send a login with update checks, so for those "not
	 * connected" says nothing. Subsites are grouped by server IP address.
	 *
	 * This is a list to review, not proof: customers can install a zip
	 * without connecting, and several networks can share a server.
	 *
	 * @param string[] $paid_slugs Slugs of add-ons that cost money.
	 * @param int      $days       Number of days to look back.
	 * @param int      $limit      Maximum networks to return.
	 * @return array[] Rows with ip_address, sites, site_url, slugs, user_id and last_seen.
	 */
	public static function get_networks_without_access(array $paid_slugs, int $days = 30, int $limit = 50): array {

		global $wpdb;

		if (empty($paid_slugs)) {
			return [];
		}

		$table_name   = self::get_table_name();
		$placeholders = implode(',', array_fill(0, count($paid_slugs), '%s'));

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
					i.ip_address,
					COUNT(DISTINCT i.site_url) AS sites,
					MIN(i.site_url) AS site_url,
					GROUP_CONCAT(DISTINCT CONCAT(i.slug_requested, ' ', COALESCE(i.installed_version, '')) ORDER BY i.slug_requested SEPARATOR ', ') AS slugs,
					MAX(i.user_id) AS user_id,
					MAX(i.last_seen) AS last_seen
				FROM {$table_name} i
				WHERE i.site_url <> ''
				AND i.core_version IS NOT NULL
				AND (i.user_id IS NULL OR i.has_access = 0)
				AND i.slug_requested IN ({$placeholders})
				AND i.last_seen >= DATE_SUB(NOW(), INTERVAL %d DAY)
				AND NOT EXISTS (
					SELECT 1 FROM {$table_name} a
					WHERE a.ip_address = i.ip_address
					AND a.slug_requested = i.slug_requested
					AND a.has_access = 1
					AND a.last_seen >= DATE_SUB(NOW(), INTERVAL %d DAY)
				)
				GROUP BY i.ip_address
				ORDER BY sites DESC, last_seen DESC
				LIMIT %d",
				array_merge(array_values($paid_slugs), [$days, $days, $limit])
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

		return $results ?: [];
	}

	/**
	 * Get slug popularity (how many unique sites checked for each slug).
	 *
	 * @param int $days  Number of days to look back.
	 * @param int $limit Maximum rows to return.
	 * @return array Array of ['slug_requested' => string, 'unique_sites' => int].
	 */
	public static function get_slug_distribution(int $days = 30, int $limit = 50): array {

		global $wpdb;

		$table_name = self::get_table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
					slug_requested,
					COUNT(DISTINCT site_url) AS unique_sites,
					SUM(check_count) AS total_checks
				FROM {$table_name}
				WHERE last_seen >= DATE_SUB(NOW(), INTERVAL %d DAY)
				GROUP BY slug_requested
				ORDER BY unique_sites DESC
				LIMIT %d",
				$days,
				$limit
			),
			ARRAY_A
		);

		return $results ?: [];
	}

	/**
	 * Get WordPress version distribution from passive installs.
	 *
	 * @param int $days Number of days to look back.
	 * @return array Array of ['wp_version' => string, 'count' => int].
	 */
	public static function get_wp_version_distribution(int $days = 30): array {

		global $wpdb;

		$table_name = self::get_table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
					wp_version,
					COUNT(DISTINCT site_url) AS count
				FROM {$table_name}
				WHERE wp_version IS NOT NULL
				AND last_seen >= DATE_SUB(NOW(), INTERVAL %d DAY)
				GROUP BY wp_version
				ORDER BY count DESC",
				$days
			),
			ARRAY_A
		);

		return $results ?: [];
	}

	/**
	 * Get recent passive install records for the admin table view.
	 *
	 * @param int $limit  Number of records to return.
	 * @param int $offset Pagination offset.
	 * @return array
	 */
	public static function get_recent_installs(int $limit = 50, int $offset = 0): array {

		global $wpdb;

		$table_name = self::get_table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
					id,
					site_url,
					ip_address,
					domain,
					wp_version,
					slug_requested,
					is_authenticated,
					user_id,
					has_access,
					installed_version,
					first_seen,
					last_seen,
					check_count
				FROM {$table_name}
				ORDER BY last_seen DESC
				LIMIT %d OFFSET %d",
				$limit,
				$offset
			),
			ARRAY_A
		);

		return $results ?: [];
	}

	/**
	 * Purge records older than PURGE_MONTHS months.
	 *
	 * @return int Number of deleted rows.
	 */
	public static function purge_old_records(): int {

		global $wpdb;

		$table_name = self::get_table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table_name} WHERE last_seen < DATE_SUB(NOW(), INTERVAL %d MONTH)",
				self::PURGE_MONTHS
			)
		);
	}
}
