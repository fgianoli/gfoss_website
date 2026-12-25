<?php
namespace GFOSS_Members;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Tabelle custom.
 *
 * gfoss_quote        — un record per (socio, anno solare). UNIQUE.
 * gfoss_candidatura  — domanda di ammissione (art. 6 Statuto). State machine:
 *
 *      cd_decision        payment_status        stato derivato
 *      ─────────────────────────────────────────────────────
 *      NULL               unpaid                pending
 *      NULL               paid                  awaiting_cd
 *      approved           unpaid                awaiting_payment
 *      approved           paid                  effective    ← crea utente WP
 *      rejected           *                     rejected
 */
class Schema {

    public static function table_quote(): string       { global $wpdb; return $wpdb->prefix . 'gfoss_quote'; }
    public static function table_candidatura(): string { global $wpdb; return $wpdb->prefix . 'gfoss_candidatura'; }
    public static function table_donazioni(): string   { global $wpdb; return $wpdb->prefix . 'gfoss_donazioni'; }
    public static function table_voti(): string        { global $wpdb; return $wpdb->prefix . 'gfoss_sondaggio_voti'; }
    public static function table_volontari(): string        { global $wpdb; return $wpdb->prefix . 'gfoss_volontari'; }
    public static function table_volontari_audit(): string  { global $wpdb; return $wpdb->prefix . 'gfoss_volontari_audit'; }
    public static function table_volontari_eventi(): string { global $wpdb; return $wpdb->prefix . 'gfoss_volontari_eventi'; }
    public static function table_votazioni(): string      { global $wpdb; return $wpdb->prefix . 'gfoss_votazioni'; }
    public static function table_voti_assemblea(): string { global $wpdb; return $wpdb->prefix . 'gfoss_voti'; }
    public static function table_votanti(): string        { global $wpdb; return $wpdb->prefix . 'gfoss_votanti'; }

    public static function maybe_upgrade(): void {
        if ( get_option( 'gfoss_members_db_version' ) !== GFOSS_MEMBERS_DB_VER ) {
            self::install();
        }
    }

    public static function install(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate();
        $t_quote = self::table_quote();
        $t_cand  = self::table_candidatura();

        $sql_quote = "CREATE TABLE $t_quote (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            anno SMALLINT UNSIGNED NOT NULL,
            importo DECIMAL(10,2) NOT NULL,
            metodo VARCHAR(32) NOT NULL DEFAULT 'bonifico',
            stato VARCHAR(16) NOT NULL DEFAULT 'pending',
            data_pagamento DATE NULL DEFAULT NULL,
            transaction_ref VARCHAR(190) NULL DEFAULT NULL,
            ricevuta_numero SMALLINT UNSIGNED NULL DEFAULT NULL,
            verbale_data DATE NULL DEFAULT NULL,
            pagatore_nome VARCHAR(190) NULL DEFAULT NULL,
            pagatore_sede VARCHAR(255) NULL DEFAULT NULL,
            pagatore_cf VARCHAR(30) NULL DEFAULT NULL,
            pagatore_piva VARCHAR(20) NULL DEFAULT NULL,
            note TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            created_by BIGINT UNSIGNED NULL DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY uniq_user_anno (user_id, anno),
            KEY ricevuta_anno (anno, ricevuta_numero),
            KEY anno (anno),
            KEY stato (stato),
            KEY transaction_ref (transaction_ref)
        ) $charset;";

        $sql_cand = "CREATE TABLE $t_cand (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NULL DEFAULT NULL,
            token VARCHAR(64) NOT NULL DEFAULT '',
            nome VARCHAR(120) NOT NULL,
            cognome VARCHAR(120) NOT NULL,
            email VARCHAR(190) NOT NULL,
            codice_fiscale VARCHAR(16) NULL DEFAULT NULL,
            data_nascita DATE NULL DEFAULT NULL,
            comune_nascita VARCHAR(120) NULL DEFAULT NULL,
            indirizzo VARCHAR(255) NULL DEFAULT NULL,
            cap VARCHAR(10) NULL DEFAULT NULL,
            citta VARCHAR(120) NULL DEFAULT NULL,
            provincia VARCHAR(2) NULL DEFAULT NULL,
            telefono VARCHAR(40) NULL DEFAULT NULL,
            professione VARCHAR(120) NULL DEFAULT NULL,
            competenze TEXT NULL,
            motivazione TEXT NULL,
            volontario TINYINT(1) NOT NULL DEFAULT 0,
            consenso_privacy TINYINT(1) NOT NULL DEFAULT 0,
            consenso_statuto TINYINT(1) NOT NULL DEFAULT 0,
            stato VARCHAR(20) NOT NULL DEFAULT 'pending',
            cd_decision VARCHAR(16) NULL DEFAULT NULL,
            reviewed_by BIGINT UNSIGNED NULL DEFAULT NULL,
            reviewed_at DATETIME NULL DEFAULT NULL,
            note_review TEXT NULL,
            payment_status VARCHAR(16) NOT NULL DEFAULT 'unpaid',
            payment_at DATETIME NULL DEFAULT NULL,
            payment_method VARCHAR(32) NULL DEFAULT NULL,
            payment_amount DECIMAL(10,2) NULL DEFAULT NULL,
            payment_txn_ref VARCHAR(190) NULL DEFAULT NULL,
            effective_at DATETIME NULL DEFAULT NULL,
            ip VARCHAR(45) NULL DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY stato (stato),
            KEY user_id (user_id),
            KEY email (email),
            KEY token (token),
            KEY payment_txn_ref (payment_txn_ref)
        ) $charset;";

        $t_don = self::table_donazioni();
        $sql_don = "CREATE TABLE $t_don (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            progetto_id BIGINT UNSIGNED NOT NULL,
            token VARCHAR(64) NOT NULL DEFAULT '',
            importo DECIMAL(10,2) NOT NULL DEFAULT 0,
            metodo VARCHAR(32) NOT NULL DEFAULT 'paypal',
            stato VARCHAR(16) NOT NULL DEFAULT 'pending',
            donatore_nome VARCHAR(160) NULL DEFAULT NULL,
            donatore_email VARCHAR(190) NULL DEFAULT NULL,
            mostra_nome TINYINT(1) NOT NULL DEFAULT 0,
            consenso_privacy TINYINT(1) NOT NULL DEFAULT 0,
            messaggio VARCHAR(255) NULL DEFAULT NULL,
            transaction_ref VARCHAR(190) NULL DEFAULT NULL,
            data_pagamento DATE NULL DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY progetto_id (progetto_id),
            KEY stato (stato),
            KEY token (token),
            KEY transaction_ref (transaction_ref)
        ) $charset;";

        $t_voti = self::table_voti();
        $sql_voti = "CREATE TABLE $t_voti (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            sondaggio_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            opzione SMALLINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY uniq_vote (sondaggio_id, user_id),
            KEY sondaggio_id (sondaggio_id)
        ) $charset;";

        // Audit log del registro volontari (append-only, gestibile via dbDelta).
        $t_vaud = self::table_volontari_audit();
        $sql_vaud = "CREATE TABLE $t_vaud (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            volontario_id BIGINT UNSIGNED NOT NULL,
            azione VARCHAR(20) NOT NULL,
            user_id BIGINT UNSIGNED NULL DEFAULT NULL,
            user_login VARCHAR(120) NULL DEFAULT NULL,
            dettaglio LONGTEXT NULL,
            ip VARCHAR(45) NULL DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY volontario_id (volontario_id),
            KEY azione (azione)
        ) $charset;";

        // Liste volontari per evento (collegamento volontario ↔ evento).
        $t_veve = self::table_volontari_eventi();
        $sql_veve = "CREATE TABLE $t_veve (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            volontario_id BIGINT UNSIGNED NOT NULL,
            evento_id BIGINT UNSIGNED NOT NULL,
            created_by BIGINT UNSIGNED NULL DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY uniq_vol_evento (volontario_id, evento_id),
            KEY evento_id (evento_id)
        ) $charset;";

        // Votazioni d'assemblea (quesiti) + voti (append-only) + turnout.
        $t_vz = self::table_votazioni();
        $sql_vz = "CREATE TABLE $t_vz (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            convocazione_id BIGINT UNSIGNED NULL DEFAULT NULL,
            ambito VARCHAR(16) NOT NULL DEFAULT 'assemblea',
            titolo VARCHAR(255) NOT NULL,
            descrizione TEXT NULL,
            tipo VARCHAR(16) NOT NULL DEFAULT 'palese',
            opzioni TEXT NULL,
            max_scelte SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            quorum SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            stato VARCHAR(16) NOT NULL DEFAULT 'bozza',
            apertura DATETIME NULL DEFAULT NULL,
            chiusura DATETIME NULL DEFAULT NULL,
            apertura_prog DATETIME NULL DEFAULT NULL,
            chiusura_prog DATETIME NULL DEFAULT NULL,
            elettorato LONGTEXT NULL,
            hash_urna VARCHAR(64) NULL DEFAULT NULL,
            created_by BIGINT UNSIGNED NULL DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY convocazione_id (convocazione_id),
            KEY ambito (ambito),
            KEY stato (stato)
        ) $charset;";

        $t_vt = self::table_voti_assemblea();
        $sql_vt = "CREATE TABLE $t_vt (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            votazione_id BIGINT UNSIGNED NOT NULL,
            opzione SMALLINT UNSIGNED NOT NULL,
            peso INT UNSIGNED NOT NULL DEFAULT 1,
            bianca TINYINT(1) NOT NULL DEFAULT 0,
            codice VARCHAR(16) NULL DEFAULT NULL,
            user_id BIGINT UNSIGNED NULL DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY votazione_id (votazione_id),
            KEY codice (codice)
        ) $charset;";

        $t_vn = self::table_votanti();
        $sql_vn = "CREATE TABLE $t_vn (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            votazione_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY uniq_voto ( votazione_id, user_id ),
            KEY votazione_id ( votazione_id )
        ) $charset;";

        dbDelta( $sql_quote );
        dbDelta( $sql_cand );
        dbDelta( $sql_don );
        dbDelta( $sql_voti );
        dbDelta( $sql_vaud );
        dbDelta( $sql_veve );
        dbDelta( $sql_vz );
        dbDelta( $sql_vt );
        dbDelta( $sql_vn );

        self::install_volontari();
        self::migrate_volontari();
        self::migrate_secret_votes();

        update_option( 'gfoss_members_db_version', GFOSS_MEMBERS_DB_VER, false );
    }

    /**
     * Una tantum: porta al giorno gli orari di votanti e schede dei voti segreti
     * già registrati (prima erano al secondo e permettevano di abbinare scheda e
     * votante) ed elimina le ricevute di voto rimaste nei transient.
     */
    private static function migrate_secret_votes(): void {
        if ( get_option( 'gfoss_members_mig_secret_votes' ) ) { return; }
        global $wpdb;
        $vz = self::table_votazioni();
        foreach ( [ self::table_votanti(), self::table_voti_assemblea() ] as $t ) {
            $wpdb->query(
                "UPDATE $t x JOIN $vz v ON v.id = x.votazione_id
                 SET x.created_at = DATE(x.created_at)
                 WHERE v.tipo = 'segreto'"
            );
        }
        $wpdb->query(
            "DELETE FROM {$wpdb->options}
             WHERE option_name LIKE '\\_transient\\_gf\\_voto\\_ric\\_%'
                OR option_name LIKE '\\_transient\\_timeout\\_gf\\_voto\\_ric\\_%'"
        );
        update_option( 'gfoss_members_mig_secret_votes', gmdate( 'Y-m-d' ), false );
    }

    /**
     * Registro volontari: tabella con SYSTEM VERSIONING di MariaDB, così ogni
     * UPDATE/DELETE conserva automaticamente le versioni storiche (inalterabilità).
     * dbDelta non gestisce le system-versioned table: si crea con query diretta.
     */
    private static function install_volontari(): void {
        global $wpdb;
        $t = self::table_volontari();
        if ( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t ) {
            return; // già presente: non tocchiamo lo storico
        }
        $charset = $wpdb->get_charset_collate();
        $cols = "
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            n_registro INT UNSIGNED NULL DEFAULT NULL,
            user_id BIGINT UNSIGNED NULL DEFAULT NULL,
            nome VARCHAR(120) NOT NULL,
            cognome VARCHAR(120) NOT NULL,
            codice_fiscale VARCHAR(16) NULL DEFAULT NULL,
            luogo_nascita VARCHAR(120) NULL DEFAULT NULL,
            data_nascita DATE NULL DEFAULT NULL,
            indirizzo VARCHAR(255) NULL DEFAULT NULL,
            cap VARCHAR(10) NULL DEFAULT NULL,
            citta VARCHAR(120) NULL DEFAULT NULL,
            provincia VARCHAR(4) NULL DEFAULT NULL,
            tipo VARCHAR(20) NOT NULL DEFAULT 'continuativo',
            data_inizio DATE NOT NULL,
            data_cessazione DATE NULL DEFAULT NULL,
            note VARCHAR(255) NULL DEFAULT NULL,
            created_by BIGINT UNSIGNED NULL DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY user_id (user_id),
            KEY tipo (tipo),
            KEY data_cessazione (data_cessazione)";
        // Tentativo con system versioning; in mancanza di supporto, fallback senza.
        $ok = $wpdb->query( "CREATE TABLE IF NOT EXISTS $t ( $cols ) $charset WITH SYSTEM VERSIONING" );
        if ( $ok === false ) {
            $wpdb->query( "CREATE TABLE IF NOT EXISTS $t ( $cols ) $charset" );
        }
    }

    /** Migrazioni in-place sulla tabella volontari (colonne aggiunte dopo la v1). */
    private static function migrate_volontari(): void {
        global $wpdb;
        $t = self::table_volontari();
        if ( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) { return; }
        $has = $wpdb->get_var( "SHOW COLUMNS FROM $t LIKE 'n_registro'" );
        if ( ! $has ) {
            // Le tabelle system-versioned vietano gli ALTER finché non si consente
            // di mantenere lo storico durante la modifica dello schema.
            $wpdb->query( 'SET @@system_versioning_alter_history = KEEP' );
            $wpdb->query( "ALTER TABLE $t ADD COLUMN n_registro INT UNSIGNED NULL DEFAULT NULL AFTER id" );
        }
    }
}
