<?php
namespace GFOSS_Accounting;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Tabelle del plugin e migrazioni.
 *
 * Versione 3:
 * - documento_file, nome del file allegato nella cartella privata (vedi Documento);
 * - donazione_id con UNIQUE, per non registrare due volte la stessa donazione;
 * - UNIQUE su quota_id, aggiunto fuori da dbDelta perche' fallirebbe sui doppioni storici.
 */
class Schema {

    public const DB_VERSION = '4'; // 4: categoria Raccolta fondi QGIS Italia

    /** Transient che limita a un tentativo l'ora l'aggiunta del vincolo UNIQUE su quota_id. */
    private const UNIQUE_RETRY = 'gfoss_acc_unique_quota_retry';

    public static function table_movement(): string { global $wpdb; return $wpdb->prefix . 'gfoss_movement'; }
    public static function table_category(): string { global $wpdb; return $wpdb->prefix . 'gfoss_acc_cat'; }

    public static function maybe_upgrade(): void {
        if ( get_option( 'gfoss_accounting_db_version' ) !== self::DB_VERSION ) {
            self::install();
        }
        // Se il vincolo su quota_id manca (doppioni presenti al momento della
        // migrazione) si riprova al massimo una volta l'ora.
        if ( ! get_transient( self::UNIQUE_RETRY ) && ! self::has_unique_quota() ) {
            set_transient( self::UNIQUE_RETRY, 1, HOUR_IN_SECONDS );
            self::add_unique_quota();
        }
    }

    public static function install(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $t_mov = self::table_movement();
        $t_cat = self::table_category();

        $sql_cat = "CREATE TABLE $t_cat (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            slug VARCHAR(60) NOT NULL,
            label VARCHAR(120) NOT NULL,
            tipo VARCHAR(8) NOT NULL DEFAULT 'entrata',
            attivo TINYINT(1) NOT NULL DEFAULT 1,
            PRIMARY KEY (id),
            UNIQUE KEY slug (slug)
        ) $charset;";

        $sql_mov = "CREATE TABLE $t_mov (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            data DATE NOT NULL,
            tipo VARCHAR(8) NOT NULL,
            categoria_slug VARCHAR(60) NOT NULL,
            importo DECIMAL(10,2) NOT NULL,
            descrizione VARCHAR(255) NOT NULL,
            socio_id BIGINT UNSIGNED NULL DEFAULT NULL,
            quota_id BIGINT UNSIGNED NULL DEFAULT NULL,
            donazione_id BIGINT UNSIGNED NULL DEFAULT NULL,
            documento_url VARCHAR(255) NULL DEFAULT NULL,
            documento_file VARCHAR(255) NULL DEFAULT NULL,
            metodo VARCHAR(32) NULL DEFAULT NULL,
            fin_5x1000 TINYINT(1) NOT NULL DEFAULT 0,
            note TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            created_by BIGINT UNSIGNED NULL DEFAULT NULL,
            PRIMARY KEY (id),
            KEY data (data),
            KEY tipo (tipo),
            KEY categoria_slug (categoria_slug),
            KEY socio_id (socio_id),
            UNIQUE KEY uniq_donazione (donazione_id)
        ) $charset;";

        dbDelta( $sql_cat );
        dbDelta( $sql_mov );

        // Categorie iniziali coerenti con art. 19 dello Statuto.
        $defaults = [
            [ 'slug' => 'quota_associativa',    'label' => 'Quota associativa',                     'tipo' => 'entrata' ],
            [ 'slug' => 'donazione',            'label' => 'Donazione',                             'tipo' => 'entrata' ],
            [ 'slug' => 'contributo_pubblico',  'label' => 'Contributo pubblico',                   'tipo' => 'entrata' ],
            [ 'slug' => 'raccolta_fondi',       'label' => 'Raccolta fondi',                        'tipo' => 'entrata' ],
            [ 'slug' => 'raccolta_fondi_qgis',  'label' => 'Raccolta fondi QGIS Italia',            'tipo' => 'entrata' ],
            [ 'slug' => 'cinque_per_mille',     'label' => '5 per mille',                            'tipo' => 'entrata' ],
            [ 'slug' => 'spesa_eventi',         'label' => 'Eventi e workshop',                      'tipo' => 'uscita' ],
            [ 'slug' => 'rimborso_volontario',  'label' => 'Rimborso spese volontari (art. 8)',     'tipo' => 'uscita' ],
            [ 'slug' => 'hosting_servizi',      'label' => 'Hosting e servizi web',                  'tipo' => 'uscita' ],
            [ 'slug' => 'commissioni_bancarie', 'label' => 'Commissioni bancarie / PayPal',          'tipo' => 'uscita' ],
            [ 'slug' => 'commercialista',       'label' => 'Commercialista / consulenze',            'tipo' => 'uscita' ],
            [ 'slug' => 'assicurazione',        'label' => 'Assicurazione (art. 26)',                'tipo' => 'uscita' ],
        ];
        foreach ( $defaults as $row ) {
            $wpdb->query( $wpdb->prepare(
                "INSERT IGNORE INTO $t_cat (slug, label, tipo) VALUES (%s, %s, %s)",
                $row['slug'], $row['label'], $row['tipo']
            ) );
        }

        self::add_unique_quota();

        update_option( 'gfoss_accounting_db_version', self::DB_VERSION, false );
    }

    // ------------------------------------------------------------------
    // Vincolo UNIQUE su quota_id
    // ------------------------------------------------------------------

    /** Vero se la tabella movimenti ha gia' l'indice UNIQUE su quota_id. */
    public static function has_unique_quota(): bool {
        global $wpdb;
        $t = self::table_movement();
        return (bool) $wpdb->get_var( "SHOW INDEX FROM $t WHERE Key_name = 'uniq_quota'" );
    }

    /**
     * Quote collegate a piu' di un movimento (doppioni creati prima del vincolo).
     * @return array<int, array{quota_id:string, n:string, ids:string}>
     */
    public static function duplicate_quote(): array {
        global $wpdb;
        $t = self::table_movement();
        return $wpdb->get_results(
            "SELECT quota_id, COUNT(*) AS n, GROUP_CONCAT(id ORDER BY id) AS ids
             FROM $t WHERE quota_id IS NOT NULL
             GROUP BY quota_id HAVING COUNT(*) > 1",
            ARRAY_A
        ) ?: [];
    }

    /**
     * Aggiunge il vincolo UNIQUE su quota_id, che impedisce i movimenti doppi
     * quando hook e riconciliazione girano insieme. Con doppioni gia' presenti
     * non tocca nulla: vanno eliminati a mano (li elenca la pagina Riconciliazione).
     */
    public static function add_unique_quota(): bool {
        global $wpdb;
        if ( self::has_unique_quota() ) { return true; }
        if ( self::duplicate_quote() ) { return false; }
        $t = self::table_movement();
        return false !== $wpdb->query( "ALTER TABLE $t ADD UNIQUE KEY uniq_quota (quota_id)" );
    }
}
