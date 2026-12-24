<?php
/**
 * Test della migrazione dello schema (RNDT_Schema_Upgrade).
 *
 * Verifica, sul driver PostgreSQL, che le colonne nuove vengano aggiunte una
 * volta sola e che un errore rimandi il tentativo invece di ripeterlo a ogni
 * richiesta.
 *
 * Uso: php tests/schema-upgrade.test.php
 *
 * @package RNDT_Manager
 */

require __DIR__ . '/bootstrap.php';
require_once RNDT_MANAGER_PATH . 'includes/database/class-rndt-schema-upgrade.php';

$db = RNDT_Database::get_instance();
update_option( 'rndt_settings', array( 'database' => array( 'type' => 'postgresql', 'user' => 'rndt' ) ) );

// ----------------------------------------------------------------------------
echo "Prima installazione aggiornata\n";

$db->queries = array();
RNDT_Schema_Upgrade::maybe_upgrade();

$expected = count( RNDT_Schema_Upgrade::get_added_columns()['rndt_metadata'] );
rndt_assert( count( $db->queries ) === $expected, "esegue $expected ALTER TABLE (eseguiti: " . count( $db->queries ) . ')' );
rndt_assert( in_array( 'ALTER TABLE rndt.rndt_metadata ADD COLUMN IF NOT EXISTS purpose TEXT', $db->queries, true ), 'ALTER con schema e IF NOT EXISTS' );
rndt_assert( RNDT_Schema_Upgrade::SCHEMA_VERSION === (int) get_option( RNDT_Schema_Upgrade::OPTION ), 'salva la versione di schema' );

$db->queries = array();
RNDT_Schema_Upgrade::maybe_upgrade();
rndt_assert( array() === $db->queries, 'al caricamento successivo non fa nulla' );

// ----------------------------------------------------------------------------
echo "\nUtente DB senza permesso di ALTER\n";

delete_option( RNDT_Schema_Upgrade::OPTION );
$db->fail_queries = true;
$db->queries      = array();
RNDT_Schema_Upgrade::maybe_upgrade();
rndt_assert( false === get_option( RNDT_Schema_Upgrade::OPTION ), 'non segna lo schema come aggiornato' );
rndt_assert( '' !== (string) get_option( 'rndt_schema_upgrade_error', '' ), 'registra l\'errore' );

$db->queries = array();
RNDT_Schema_Upgrade::maybe_upgrade();
rndt_assert( array() === $db->queries, 'non riprova subito alla richiesta successiva' );

update_option( 'rndt_schema_upgrade_retry', time() - 1 );
$db->fail_queries = false;
RNDT_Schema_Upgrade::maybe_upgrade();
rndt_assert( RNDT_Schema_Upgrade::SCHEMA_VERSION === (int) get_option( RNDT_Schema_Upgrade::OPTION ), 'dopo l\'attesa riprova e completa' );
rndt_assert( false === get_option( 'rndt_schema_upgrade_error' ), 'cancella l\'errore registrato' );

// ----------------------------------------------------------------------------
echo "\nDatabase non configurato\n";

delete_option( RNDT_Schema_Upgrade::OPTION );
update_option( 'rndt_settings', array() );
$db->queries = array();
RNDT_Schema_Upgrade::maybe_upgrade();
rndt_assert( array() === $db->queries && false === get_option( RNDT_Schema_Upgrade::OPTION ), 'non tocca nulla finché manca la connessione' );

rndt_test_done();
