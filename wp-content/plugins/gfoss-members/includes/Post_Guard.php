<?php
namespace GFOSS_Members;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Controllo sugli ID di contenuto che arrivano dalle console front-end
 * (news, eventi, convocazioni).
 *
 * Quelle console ricevono l'ID dal browser: senza questo controllo chi poteva
 * pubblicare una news poteva aprire, sovrascrivere o cestinare qualsiasi
 * contenuto del sito (pagine, documenti riservati, votazioni).
 */
class Post_Guard {

    /**
     * Restituisce il contenuto se esiste, e' del tipo atteso e non e' nel cestino.
     * Con $meta_cap (es. 'edit_post', 'delete_post') verifica anche il permesso
     * di WordPress su quel singolo contenuto.
     */
    public static function find( int $id, string $post_type, ?string $meta_cap = null ): ?\WP_Post {
        if ( $id <= 0 ) { return null; }
        $post = get_post( $id );
        if ( ! $post || $post->post_type !== $post_type || $post->post_status === 'trash' ) { return null; }
        if ( $meta_cap !== null && ! current_user_can( $meta_cap, $post->ID ) ) { return null; }
        return $post;
    }

    /** Come find(), ma interrompe la richiesta se il contenuto non e' ammesso. */
    public static function require( int $id, string $post_type, ?string $meta_cap = null ): \WP_Post {
        $post = self::find( $id, $post_type, $meta_cap );
        if ( ! $post ) { wp_die( 'Contenuto non trovato o non modificabile da questa console.', 403 ); }
        return $post;
    }
}
