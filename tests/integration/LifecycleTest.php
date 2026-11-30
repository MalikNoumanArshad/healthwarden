<?php
/**
 * Activation, deactivation, database upgrades and uninstall.
 *
 * @package HealthWarden\Tests
 */

namespace HealthWarden\Tests;

use HealthWarden\Activator;
use HealthWarden\Database;
use HealthWarden\Deactivator;
use HealthWarden\Issues;
use HealthWarden\Scheduler;
use HealthWarden\Settings;

/**
 * @covers \HealthWarden\Activator
 * @covers \HealthWarden\Deactivator
 * @covers \HealthWarden\Database
 */
class LifecycleTest extends TestCase {

	protected function tearDown(): void {
		// Leave the environment installed and scheduled for the other tests.
		delete_option( Database::VERSION_OPTION );
		Database::maybe_upgrade();
		Scheduler::sync();
		parent::tearDown();
	}

	public function test_activation_installs_tables_defaults_and_maintenance_cron(): void {
		Database::drop_tables();
		delete_option( Settings::OPTION );
		Scheduler::clear_all();

		Activator::activate();

		$this->assertTrue( Database::tables_exist() );
		$this->assertSame( HEALTHWARDEN_DB_VERSION, get_option( Database::VERSION_OPTION ) );
		$this->assertSame( Settings::defaults(), get_option( Settings::OPTION ) );
		$this->assertNotFalse( wp_next_scheduled( Scheduler::HOOK_MAINTENANCE ) );
		$this->assertFalse( wp_next_scheduled( Scheduler::HOOK_SCAN ), 'No scheduled scans until the administrator enables them.' );
		$this->assertFalse( (bool) Settings::get( 'notify_enabled' ), 'Email is off by default.' );
	}

	public function test_activation_is_idempotent_and_keeps_existing_data_and_settings(): void {
		Settings::update( array( 'batch_size' => 7 ) );
		$id = Issues::report( 1, 'links', array( 'type' => 'x', 'severity' => 'low', 'title' => 'Keep me' ) );
		Activator::activate();
		Activator::activate();
		$this->assertSame( 7, (int) Settings::get( 'batch_size' ) );
		$this->assertNotNull( Issues::get( $id ) );
	}

	public function test_deactivation_removes_cron_but_keeps_data(): void {
		Settings::update( array( 'schedule' => 'weekly' ) );
		$this->assertNotFalse( wp_next_scheduled( Scheduler::HOOK_SCAN ) );
		$id = Issues::report( 1, 'links', array( 'type' => 'x', 'severity' => 'low', 'title' => 'Survives' ) );

		Deactivator::deactivate();

		$this->assertFalse( wp_next_scheduled( Scheduler::HOOK_SCAN ) );
		$this->assertFalse( wp_next_scheduled( Scheduler::HOOK_MAINTENANCE ) );
		$this->assertTrue( Database::tables_exist() );
		$this->assertNotNull( Issues::get( $id ) );
	}

	public function test_upgrade_from_older_schema_adds_missing_columns_and_keeps_rows(): void {
		global $wpdb;
		$id    = Issues::report( 1, 'links', array( 'type' => 'x', 'severity' => 'low', 'title' => 'Old row' ) );
		$table = Database::table( 'urls' );
		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN content_type" ); // phpcs:ignore WordPress.DB
		update_option( Database::VERSION_OPTION, '0.9.0' );
		$this->assertFalse( Database::is_current() );

		Database::maybe_upgrade();

		$this->assertTrue( Database::is_current() );
		$this->assertContains( 'content_type', $wpdb->get_col( "DESCRIBE {$table}" ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( 'Old row', Issues::get( $id )->title );
	}

	public function test_upgrade_runs_once_when_called_concurrently(): void {
		update_option( Database::VERSION_OPTION, '0.9.0' );
		$lock = new \HealthWarden\Lock( 'db_upgrade', 60 );
		$this->assertTrue( $lock->acquire() );
		Database::maybe_upgrade(); // Another process holds the lock: does nothing.
		$this->assertSame( '0.9.0', get_option( Database::VERSION_OPTION ) );
		$lock->release();
		Database::maybe_upgrade();
		$this->assertTrue( Database::is_current() );
	}

	public function test_uninstall_keeps_data_by_default(): void {
		$id = Issues::report( 1, 'links', array( 'type' => 'x', 'severity' => 'low', 'title' => 'Keep' ) );
		$this->run_uninstall();
		$this->assertTrue( Database::tables_exist(), 'Data is kept unless the administrator chose deletion.' );
		$this->assertNotNull( Issues::get( $id ) );
		$this->assertNotFalse( get_option( Settings::OPTION ) );
	}

	public function test_uninstall_deletes_everything_when_chosen(): void {
		Settings::update( array( 'delete_data_on_uninstall' => true ) );
		update_user_meta( 1, 'healthwarden_onboarding_dismissed', 1 );
		$this->run_uninstall();
		$this->assertFalse( Database::tables_exist() );
		$this->assertFalse( get_option( Settings::OPTION ) );
		$this->assertFalse( get_option( Database::VERSION_OPTION ) );
		$this->assertSame( '', get_user_meta( 1, 'healthwarden_onboarding_dismissed', true ) );
	}

	/**
	 * Run uninstall.php's per-site routine.
	 */
	private function run_uninstall(): void {
		if ( ! function_exists( 'healthwarden_uninstall_site' ) ) {
			if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
				define( 'WP_UNINSTALL_PLUGIN', 'healthwarden/healthwarden.php' );
			}
			// Including the file also runs it once for this (single) site.
			require HEALTHWARDEN_DIR . 'uninstall.php';
			return;
		}
		healthwarden_uninstall_site();
	}
}
