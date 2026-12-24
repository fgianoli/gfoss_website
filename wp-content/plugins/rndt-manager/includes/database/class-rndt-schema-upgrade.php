<?php
/**
 * Aggiornamento dello schema del database su installazioni esistenti
 *
 * Le tabelle sono create solo all'attivazione del plugin (CREATE TABLE IF NOT
 * EXISTS), che non aggiunge colonne a tabelle già esistenti. Questa classe
 * aggiunge le colonne introdotte dopo la prima installazione, una volta sola
 * per versione di schema, al primo caricamento del plugin aggiornato.
 *
 * Le stesse colonne sono presenti anche nei CREATE TABLE dei due driver, per
 * le installazioni nuove.
 *
 * @package RNDT_Manager
 * @since 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Classe RNDT_Schema_Upgrade
 */
class RNDT_Schema_Upgrade {

    /**
     * Versione corrente dello schema. Aumentarla quando si aggiungono colonne.
     */
    const SCHEMA_VERSION = 2;

    /**
     * Opzione WordPress con la versione di schema già applicata.
     */
    const OPTION = 'rndt_schema_version';

    /**
     * Colonne aggiunte dopo la prima installazione, per tabella.
     *
     * Tipi validi sia per PostgreSQL sia per MySQL/MariaDB.
     *
     * @return array<string,array<string,string>> tabella => colonna => tipo
     */
    public static function get_added_columns() {
        return array(
            // Schema 2: campi del passo Identificazione che il form mostrava
            // ma che non venivano salvati.
            'rndt_metadata' => array(
                'alternate_title' => 'TEXT',
                'purpose'         => 'TEXT',
                'status'          => 'VARCHAR(50)',
                'edition'         => 'VARCHAR(100)',
                'series_name'     => 'TEXT',
                'series_issue'    => 'VARCHAR(100)',
            ),
        );
    }

    /**
     * Applica le migrazioni se lo schema salvato è più vecchio.
     *
     * Non fa nulla se il database non è configurato o non risponde: riproverà
     * al caricamento successivo. La versione viene salvata solo se tutte le
     * colonne sono state aggiunte.
     */
    public static function maybe_upgrade() {
        if ( (int) get_option( self::OPTION, 1 ) >= self::SCHEMA_VERSION ) {
            return;
        }

        // Dopo un tentativo fallito (es. utente DB senza permesso di ALTER)
        // si riprova dopo un'ora, non a ogni richiesta.
        if ( (int) get_option( 'rndt_schema_upgrade_retry', 0 ) > time() ) {
            return;
        }

        $settings = get_option( 'rndt_settings', array() );
        $db_type  = $settings['database']['type'] ?? 'postgresql';
        if ( 'postgresql' === $db_type && empty( $settings['database']['user'] ) ) {
            return;
        }

        $db = RNDT_Database::get_instance();
        if ( ! $db->get_connection() ) {
            return;
        }

        $ok = true;
        foreach ( self::get_added_columns() as $table => $columns ) {
            foreach ( $columns as $column => $type ) {
                $ok = self::add_column( $db, $table, $column, $type ) && $ok;
            }
        }

        if ( $ok ) {
            update_option( self::OPTION, self::SCHEMA_VERSION );
            delete_option( 'rndt_schema_upgrade_error' );
            delete_option( 'rndt_schema_upgrade_retry' );
        } else {
            update_option( 'rndt_schema_upgrade_error', $db->get_last_error() );
            update_option( 'rndt_schema_upgrade_retry', time() + HOUR_IN_SECONDS );
        }
    }

    /**
     * Aggiunge una colonna se non esiste già.
     *
     * @param RNDT_Database $db     Database
     * @param string        $table  Tabella
     * @param string        $column Colonna
     * @param string        $type   Tipo SQL
     * @return bool true se la colonna esiste al termine
     */
    private static function add_column( $db, $table, $column, $type ) {
        if ( 'wordpress' === $db->get_driver_type() ) {
            // MySQL non ha ADD COLUMN IF NOT EXISTS: si controlla prima.
            $exists = $db->get_var(
                'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
                array( ':t' => $table, ':c' => $column )
            );
            if ( (int) $exists > 0 ) {
                return true;
            }
            return false !== $db->query( "ALTER TABLE {$table} ADD COLUMN {$column} {$type} NULL" );
        }

        $schema = $db->get_schema();
        $target = $schema ? "{$schema}.{$table}" : $table;
        return false !== $db->query( "ALTER TABLE {$target} ADD COLUMN IF NOT EXISTS {$column} {$type}" );
    }
}
