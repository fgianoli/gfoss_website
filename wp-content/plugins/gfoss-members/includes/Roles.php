<?php
namespace GFOSS_Members;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Ruoli associativi modellati sugli organi statutari (artt. 10, 15, 16, 17 dello Statuto).
 *
 *   gfoss_socio        — base: legge la sua quota, scarica la tessera, vede i documenti riservati
 *   gfoss_consigliere  — membro del Consiglio Direttivo: approva/rifiuta candidature + pubblica le News
 *   gfoss_tesoriere    — accesso esclusivo a contabilità (capability gestita dal plugin gfoss-accounting)
 *   gfoss_presidente   — vista completa: consigliere + tesoriere + comunicazione + assemblee (tutto tranne le chiavi tecniche di WP)
 *   gfoss_revisore     — sola lettura su contabilità + bilanci
 *
 * I ruoli sono accumulabili sul singolo utente WP (un socio può essere anche consigliere e tesoriere).
 */
class Roles {

    public const CAP_VIEW_OWN_QUOTA       = 'gfoss_view_own_quota';
    public const CAP_DOWNLOAD_TESSERA     = 'gfoss_download_tessera';
    public const CAP_READ_PRIVATE_DOCS    = 'gfoss_read_private_docs';

    public const CAP_REVIEW_CANDIDATURE   = 'gfoss_review_candidature';
    public const CAP_MANAGE_SOCI          = 'gfoss_manage_soci';
    public const CAP_MANAGE_QUOTE         = 'gfoss_manage_quote';
    public const CAP_EXPORT_REGISTRO      = 'gfoss_export_registro';
    public const CAP_MANAGE_ASSEMBLEE     = 'gfoss_manage_assemblee';
    public const CAP_MANAGE_VOLONTARI     = 'gfoss_manage_volontari';

    public const CAP_VIEW_ACCOUNTING      = 'gfoss_view_accounting';
    public const CAP_MANAGE_ACCOUNTING    = 'gfoss_manage_accounting';

    /**
     * Ruoli associativi assegnabili dalla scheda socio (slug => etichetta).
     * Esclude 'gfoss_archiviato' (gestito da Archivio) e i ruoli tecnici di WP.
     */
    public static function assignable_roles(): array {
        return [
            'gfoss_socio'         => 'Socio',
            'gfoss_consigliere'   => 'Consigliere',
            'gfoss_presidente'    => 'Presidente',
            'gfoss_tesoriere'     => 'Tesoriere',
            'gfoss_revisore'      => 'Revisore',
            'gfoss_comunicazione' => 'Comunicazione',
            'gfoss_segreteria'    => 'Segreteria',
            Qgis::ROLE_MEMBER     => 'Membro QGIS Italia',
            Qgis::ROLE_PSC        => 'PSC QGIS Italia',
        ];
    }

    public static function register( bool $force = false ): void {
        $current_version = get_option( 'gfoss_members_roles_version' );
        if ( ! $force && $current_version === GFOSS_MEMBERS_VERSION ) { return; }

        $caps_socio       = self::caps_socio();
        // Consigliere: direttivo + comunicazione (può scrivere e pubblicare le News).
        $caps_consigliere = array_merge( $caps_socio, self::caps_consigliere(), self::caps_comunicazione() );
        // Presidente: vista completa sull'ambito associativo (direttivo + tesoreria +
        // comunicazione + assemblee). Restano escluse solo le chiavi tecniche di WP
        // (plugin/temi/impostazioni/utenti), riservate all'Amministratore.
        $caps_presidente  = array_merge(
            $caps_consigliere, self::caps_tesoriere(), self::caps_comunicazione(),
            [ self::CAP_MANAGE_ASSEMBLEE => true ]
        );
        $caps_tesoriere   = array_merge( $caps_socio, self::caps_tesoriere() );
        $caps_revisore    = array_merge( $caps_socio, [ self::CAP_VIEW_ACCOUNTING => true ] );
        $caps_comunicazione = array_merge( $caps_socio, self::caps_comunicazione() );
        // Segreteria: gestione associativa COMPLETA (soci, quote, contabilità, assemblee,
        // comunicazioni, news) ma SENZA le chiavi tecniche di WordPress (plugin/temi/impostazioni).
        $caps_segreteria = array_merge(
            $caps_socio, self::caps_consigliere(), self::caps_tesoriere(), self::caps_comunicazione(),
            [ self::CAP_MANAGE_ASSEMBLEE => true ]
        );

        self::upsert_role( 'gfoss_socio',         __( 'Socio GFOSS', 'gfoss-members' ),   $caps_socio );
        self::upsert_role( 'gfoss_consigliere',   __( 'Consigliere',  'gfoss-members' ),   $caps_consigliere );
        self::upsert_role( 'gfoss_presidente',    __( 'Presidente',   'gfoss-members' ),   $caps_presidente );
        self::upsert_role( 'gfoss_tesoriere',     __( 'Tesoriere',    'gfoss-members' ),   $caps_tesoriere );
        self::upsert_role( 'gfoss_revisore',      __( 'Revisore',     'gfoss-members' ),   $caps_revisore );
        self::upsert_role( 'gfoss_comunicazione', __( 'Comunicazione', 'gfoss-members' ),  $caps_comunicazione );
        self::upsert_role( 'gfoss_segreteria',    __( 'Segreteria', 'gfoss-members' ),     $caps_segreteria );
        self::upsert_role( 'gfoss_archiviato',    __( 'Socio archiviato', 'gfoss-members' ), [ 'read' => true ] );

        // QGIS Italia: ruoli aggiuntivi da cumulare a quello di socio (vedi Qgis).
        self::upsert_role( Qgis::ROLE_MEMBER, __( 'Membro QGIS Italia', 'gfoss-members' ), Qgis::caps_member() );
        self::upsert_role( Qgis::ROLE_PSC,    __( 'PSC QGIS Italia', 'gfoss-members' ),    Qgis::caps_psc() );

        // Administrator ottiene tutto.
        $admin = get_role( 'administrator' );
        if ( $admin ) {
            foreach ( array_keys( array_merge( $caps_consigliere, $caps_tesoriere, $caps_presidente, $caps_comunicazione, Qgis::caps_psc() ) ) as $cap ) {
                $admin->add_cap( $cap );
            }
        }

        update_option( 'gfoss_members_roles_version', GFOSS_MEMBERS_VERSION, false );
    }

    private static function caps_socio(): array {
        return array_merge( [
            'read'                          => true,
            self::CAP_VIEW_OWN_QUOTA        => true,
            self::CAP_DOWNLOAD_TESSERA      => true,
            self::CAP_READ_PRIVATE_DOCS     => true,
        ], self::caps_rndt() );
    }

    /**
     * Capability del plugin RNDT Manager concesse ai soci: possono creare e
     * gestire i PROPRI metadati RNDT (non quelli altrui) e generare l'XML.
     * Restano agli amministratori la pubblicazione su CSW e le impostazioni.
     * (Sono semplici stringhe: innocue se il plugin RNDT non è attivo.)
     */
    private static function caps_rndt(): array {
        return [
            'manage_rndt_metadata'                 => true,
            'edit_rndt_metadata'                   => true,
            'read_rndt_metadata'                   => true,
            'delete_rndt_metadata'                 => true,
            'edit_rndt_metadata_items'             => true,
            'publish_rndt_metadata_items'          => true,
            'read_private_rndt_metadata_items'     => true,
            'delete_rndt_metadata_items'           => true,
            'edit_published_rndt_metadata_items'   => true,
            'delete_published_rndt_metadata_items' => true,
            'edit_private_rndt_metadata_items'     => true,
            'delete_private_rndt_metadata_items'   => true,
            // Niente upload_files: l'editor RNDT non usa la Media Library, e con
            // quel permesso ogni socio poteva sfogliarla tutta (verbali compresi).
        ];
    }

    private static function caps_consigliere(): array {
        return [
            self::CAP_REVIEW_CANDIDATURE    => true,
            self::CAP_MANAGE_SOCI           => true,
            self::CAP_EXPORT_REGISTRO       => true,
            self::CAP_VIEW_ACCOUNTING       => true,
            self::CAP_MANAGE_VOLONTARI      => true,
        ];
    }

    private static function caps_tesoriere(): array {
        return [
            self::CAP_MANAGE_QUOTE          => true,
            self::CAP_VIEW_ACCOUNTING       => true,
            self::CAP_MANAGE_ACCOUNTING     => true,
            self::CAP_EXPORT_REGISTRO       => true,
            self::CAP_MANAGE_VOLONTARI      => true,
        ];
    }

    /**
     * Comunicazione: socio che può creare e pubblicare le News del sito
     * (capability sui post WordPress = News). Niente accesso a soci/contabilità.
     */
    private static function caps_comunicazione(): array {
        return [
            'upload_files'           => true,
            'edit_posts'             => true,
            'edit_others_posts'      => true,
            'edit_published_posts'   => true,
            'publish_posts'          => true,
            'delete_posts'           => true,
            'delete_published_posts' => true,
            'delete_others_posts'    => true,
            'manage_categories'      => true,
        ];
    }

    /**
     * Capability concesse in passato e poi tolte: vanno rimosse dai ruoli già
     * salvati nel database, perché upsert_role() di suo aggiunge soltanto.
     */
    private const REVOKED_CAPS = [ 'upload_files' ];

    private static function upsert_role( string $slug, string $label, array $caps ): void {
        $existing = get_role( $slug );
        if ( $existing ) {
            // Refresh caps without nuking the role (preserve user assignments).
            foreach ( $caps as $cap => $grant ) {
                $existing->add_cap( $cap, (bool) $grant );
            }
            foreach ( self::REVOKED_CAPS as $cap ) {
                if ( empty( $caps[ $cap ] ) && $existing->has_cap( $cap ) ) { $existing->remove_cap( $cap ); }
            }
            return;
        }
        add_role( $slug, $label, $caps );
    }
}
