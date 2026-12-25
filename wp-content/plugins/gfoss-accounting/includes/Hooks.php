<?php
namespace GFOSS_Accounting;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Hooks cross-plugin: ogni quota associativa pagata diventa automaticamente
 * un movimento di entrata in categoria 'quota_associativa', ogni donazione
 * confermata un'entrata in 'raccolta_fondi'.
 *
 * Idempotente: il controllo preventivo evita il lavoro inutile, i vincoli
 * UNIQUE su quota_id e donazione_id evitano i doppioni anche quando hook e
 * riconciliazione girano nello stesso istante.
 */
class Hooks {

    public static function init(): void {
        add_action( 'gfoss_members_quota_paid', [ __CLASS__, 'on_quota_paid' ], 10, 5 );
        add_action( 'gfoss_members_donazione_paid', [ __CLASS__, 'on_donazione_paid' ], 10, 5 );
    }

    /** Ogni donazione confermata diventa un'entrata in categoria "Raccolta fondi". */
    public static function on_donazione_paid( int $don_id, int $progetto_id, float $importo, string $metodo, ?string $txn ): void {
        if ( $don_id <= 0 || Movement::exists_for_donazione( $don_id ) ) { return; }

        $data = null;
        if ( class_exists( '\\GFOSS_Members\\Schema' ) && method_exists( '\\GFOSS_Members\\Schema', 'table_donazioni' ) ) {
            global $wpdb;
            $data = $wpdb->get_var( $wpdb->prepare(
                'SELECT data_pagamento FROM ' . \GFOSS_Members\Schema::table_donazioni() . ' WHERE id = %d', $don_id
            ) );
        }

        $title = get_the_title( $progetto_id ) ?: ( 'Progetto #' . $progetto_id );
        // Le campagne di QGIS Italia hanno una categoria propria, così la loro
        // raccolta si rendiconta a parte (stessa sezione C del rendiconto).
        $qgis = get_post_meta( $progetto_id, '_gf_pr_ambito', true ) === 'qgis';
        Movement::create( [
            'data'           => $data ?: current_time( 'Y-m-d' ),
            'tipo'           => 'entrata',
            'categoria_slug' => $qgis ? 'raccolta_fondi_qgis' : 'raccolta_fondi',
            'importo'        => $importo,
            'descrizione'    => ( $qgis ? 'Donazione QGIS Italia — ' : 'Donazione — ' ) . $title,
            'donazione_id'   => $don_id,
            'metodo'         => $metodo,
            'note'           => ( $txn ? "txn: {$txn} · " : '' ) . 'donazione #' . $don_id,
        ] );
    }

    public static function on_quota_paid( int $quota_id, int $user_id, int $anno, string $metodo, ?string $txn ): void {
        self::ensure_movement_for_quota( $quota_id, $user_id, $anno, $metodo, $txn );
    }

    /**
     * Crea (se manca) il movimento di entrata per una quota pagata. Idempotente.
     * Usato sia dall'hook sia dalla riconciliazione. Ritorna l'id del movimento
     * creato, 0 se esisteva gia'.
     */
    public static function ensure_movement_for_quota( int $quota_id, int $user_id, int $anno, string $metodo = '', ?string $txn = null ): int {
        if ( Movement::exists_for_quota( $quota_id ) ) { return 0; }

        // Importo reale e data del pagamento dalla riga quota.
        global $wpdb;
        $quota = null;
        if ( class_exists( '\\GFOSS_Members\\Schema' ) ) {
            $quota = $wpdb->get_row( $wpdb->prepare(
                'SELECT importo, data_pagamento FROM ' . \GFOSS_Members\Schema::table_quote() . ' WHERE id = %d', $quota_id
            ), ARRAY_A );
        }

        // La quota standard vale solo se l'importo non e' registrato: una quota
        // onoraria a 0 € resta 0 € (prima diventava 30 €).
        $importo = ( $quota && $quota['importo'] !== null )
            ? (float) $quota['importo']
            : (float) ( defined( 'GFOSS_QUOTA_AMOUNT' ) ? GFOSS_QUOTA_AMOUNT : 30 );

        $u    = get_userdata( $user_id );
        $name = $u ? $u->display_name : "Socio #{$user_id}";

        return Movement::create( [
            // Data del pagamento, non della registrazione: una quota pagata a
            // dicembre e riconciliata a gennaio resta nell'anno giusto.
            'data'           => ! empty( $quota['data_pagamento'] ) ? $quota['data_pagamento'] : current_time( 'Y-m-d' ),
            'tipo'           => 'entrata',
            'categoria_slug' => 'quota_associativa',
            'importo'        => $importo,
            'descrizione'    => "Quota {$anno} — {$name}",
            'socio_id'       => $user_id,
            'quota_id'       => $quota_id,
            'metodo'         => $metodo,
            'note'           => $txn ? "txn: {$txn}" : null,
        ] );
    }
}
