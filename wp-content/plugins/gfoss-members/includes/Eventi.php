<?php
namespace GFOSS_Members;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Eventi / workshop con iscrizione dei soci.
 *
 *   - CPT 'gfoss_evento' gestito da admin/CD
 *   - Meta: data/ora, luogo, scadenza iscrizioni, posti massimi
 *   - Iscrizione: i soci loggati si iscrivono/cancellano (post meta _gfoss_iscritti)
 *   - Shortcode [gfoss_eventi] elenca i prossimi eventi con pulsante iscrizione
 */
class Eventi {

    public const CPT = 'gfoss_evento';

    /** Ambito dell'evento: '' GFOSS.it, 'qgis' QGIS Italia (gestito dal PSC). */
    public const META_AMBITO = '_gf_ev_ambito';

    public static function ambito( int $id ): string {
        return (string) get_post_meta( $id, self::META_AMBITO, true ) === Qgis::AMBITO ? Qgis::AMBITO : '';
    }

    public static function init(): void {
        add_action( 'init',                   [ __CLASS__, 'register_cpt' ] );
        add_action( 'add_meta_boxes',         [ __CLASS__, 'metabox' ] );
        add_action( 'save_post_' . self::CPT, [ __CLASS__, 'save' ], 10, 2 );
        add_shortcode( 'gfoss_eventi',        [ __CLASS__, 'shortcode' ] );
        add_action( 'admin_post_gfoss_evento_iscrizione', [ __CLASS__, 'handle_iscrizione' ] );
        add_filter( 'manage_' . self::CPT . '_posts_columns',       [ __CLASS__, 'columns' ] );
        add_action( 'manage_' . self::CPT . '_posts_custom_column', [ __CLASS__, 'column_value' ], 10, 2 );
    }

    public static function register_cpt(): void {
        register_post_type( self::CPT, [
            'labels' => [
                'name'          => 'Eventi',
                'singular_name' => 'Evento',
                'add_new'       => 'Aggiungi evento',
                'add_new_item'  => 'Nuovo evento',
                'edit_item'     => 'Modifica evento',
                'menu_name'     => 'Eventi',
            ],
            'public'             => true,
            'has_archive'        => false,
            'publicly_queryable' => false, // niente single: il dettaglio è nello shortcode
            'show_ui'            => true,
            'show_in_menu'       => 'gfoss-associazione',
            'capability_type'    => 'post',
            'map_meta_cap'       => true,
            'capabilities'       => [
                'edit_posts'        => Roles::CAP_MANAGE_SOCI,
                'edit_others_posts' => Roles::CAP_MANAGE_SOCI,
                'publish_posts'     => Roles::CAP_MANAGE_SOCI,
            ],
            'supports'           => [ 'title', 'editor', 'thumbnail' ],
            'menu_icon'          => 'dashicons-calendar-alt',
        ] );
    }

    public static function metabox(): void {
        // 'normal' + 'high' → riquadro ben visibile sotto il titolo/editor.
        add_meta_box( 'gfoss_evento_meta', 'Dettagli evento', [ __CLASS__, 'render_metabox' ], self::CPT, 'normal', 'high' );
        add_meta_box( 'gfoss_evento_iscritti', 'Iscritti', [ __CLASS__, 'render_iscritti' ], self::CPT, 'normal', 'default' );
    }

    public static function render_metabox( \WP_Post $post ): void {
        $data    = (string) get_post_meta( $post->ID, '_gf_ev_data', true );
        $fine    = (string) get_post_meta( $post->ID, '_gf_ev_data_fine', true );
        $luogo   = (string) get_post_meta( $post->ID, '_gf_ev_luogo', true );
        $indir   = (string) get_post_meta( $post->ID, '_gf_ev_indirizzo', true );
        $url     = (string) get_post_meta( $post->ID, '_gf_ev_url', true );
        $scad    = (string) get_post_meta( $post->ID, '_gf_ev_scadenza', true );
        $posti   = (string) get_post_meta( $post->ID, '_gf_ev_posti', true );
        wp_nonce_field( 'gfoss_evento_meta_' . $post->ID, '_gfoss_evento_nonce' );
        ?>
        <p class="description" style="margin:0 0 12px">Compila questi campi: appariranno in modo uniforme nella pagina <strong>Eventi</strong>. Il <em>titolo</em> e la <em>descrizione</em> sono qui sopra.</p>
        <style>.gf-ev-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px;max-width:760px}.gf-ev-grid label{font-weight:600;display:block;margin-bottom:4px}.gf-ev-grid .full{grid-column:1 / -1}</style>
        <div class="gf-ev-grid">
            <p><label>Inizio (data e ora)</label>
                <input type="datetime-local" name="gf_ev_data" value="<?php echo esc_attr( $data ); ?>" class="widefat"></p>
            <p><label>Fine <small>(facoltativa)</small></label>
                <input type="datetime-local" name="gf_ev_data_fine" value="<?php echo esc_attr( $fine ); ?>" class="widefat"></p>
            <p><label>Luogo</label>
                <input type="text" name="gf_ev_luogo" value="<?php echo esc_attr( $luogo ); ?>" class="widefat" placeholder="es. Università di Trento / Online"></p>
            <p><label>Indirizzo <small>(facoltativo)</small></label>
                <input type="text" name="gf_ev_indirizzo" value="<?php echo esc_attr( $indir ); ?>" class="widefat" placeholder="via, città"></p>
            <p><label>Scadenza iscrizioni</label>
                <input type="date" name="gf_ev_scadenza" value="<?php echo esc_attr( $scad ); ?>" class="widefat"></p>
            <p><label>Posti <small>(0 = illimitati)</small></label>
                <input type="number" name="gf_ev_posti" value="<?php echo esc_attr( $posti ); ?>" class="widefat" min="0"></p>
            <p class="full"><label>Link esterno <small>(sito dell'evento, facoltativo)</small></label>
                <input type="url" name="gf_ev_url" value="<?php echo esc_attr( $url ); ?>" class="widefat" placeholder="https://2026.foss4g.it/"></p>
            <p><label>Ambito</label>
                <select name="gf_ev_ambito" class="widefat">
                    <option value="" <?php selected( self::ambito( $post->ID ), '' ); ?>>GFOSS.it</option>
                    <option value="qgis" <?php selected( self::ambito( $post->ID ), 'qgis' ); ?>>QGIS Italia (gestito dal PSC)</option>
                </select></p>
        </div>
        <?php
    }

    public static function render_iscritti( \WP_Post $post ): void {
        $ids = self::iscritti( $post->ID );
        if ( ! $ids ) { echo '<p>Nessun iscritto.</p>'; return; }
        echo '<ol>';
        foreach ( $ids as $uid ) {
            $u = get_userdata( $uid );
            if ( $u ) { echo '<li>' . esc_html( $u->display_name ) . ' — ' . esc_html( $u->user_email ) . '</li>'; }
        }
        echo '</ol>';
    }

    public static function save( int $post_id, \WP_Post $post ): void {
        if ( ! isset( $_POST['_gfoss_evento_nonce'] )
             || ! wp_verify_nonce( $_POST['_gfoss_evento_nonce'], 'gfoss_evento_meta_' . $post_id ) ) { return; }
        if ( ! current_user_can( Roles::CAP_MANAGE_SOCI ) ) { return; }
        update_post_meta( $post_id, '_gf_ev_data',      sanitize_text_field( wp_unslash( $_POST['gf_ev_data'] ?? '' ) ) );
        update_post_meta( $post_id, '_gf_ev_data_fine', sanitize_text_field( wp_unslash( $_POST['gf_ev_data_fine'] ?? '' ) ) );
        update_post_meta( $post_id, '_gf_ev_luogo',     sanitize_text_field( wp_unslash( $_POST['gf_ev_luogo'] ?? '' ) ) );
        update_post_meta( $post_id, '_gf_ev_indirizzo', sanitize_text_field( wp_unslash( $_POST['gf_ev_indirizzo'] ?? '' ) ) );
        update_post_meta( $post_id, '_gf_ev_url',       esc_url_raw( wp_unslash( $_POST['gf_ev_url'] ?? '' ) ) );
        update_post_meta( $post_id, '_gf_ev_scadenza',  sanitize_text_field( wp_unslash( $_POST['gf_ev_scadenza'] ?? '' ) ) );
        update_post_meta( $post_id, '_gf_ev_posti',     (int) ( $_POST['gf_ev_posti'] ?? 0 ) );
        update_post_meta( $post_id, self::META_AMBITO,  sanitize_key( (string) ( $_POST['gf_ev_ambito'] ?? '' ) ) === Qgis::AMBITO ? Qgis::AMBITO : '' );
    }

    /** Intervallo date leggibile: singolo giorno, multi-giorno o con orario. */
    private static function format_date( string $start, string $end ): string {
        if ( ! $start ) { return ''; }
        $ts = strtotime( $start );
        $te = $end ? strtotime( $end ) : 0;
        $same_day = $te && date( 'Y-m-d', $ts ) === date( 'Y-m-d', $te );
        if ( $te && ! $same_day ) {
            // Multi-giorno: "dal 9 al 11 luglio 2026"
            return 'dal ' . date_i18n( 'j', $ts ) . ' al ' . date_i18n( 'j F Y', $te );
        }
        $out = date_i18n( 'j F Y', $ts );
        if ( date( 'H:i', $ts ) !== '00:00' ) { $out .= ', ore ' . date_i18n( 'H:i', $ts ); }
        return $out;
    }

    /** @return int[] */
    public static function iscritti( int $event_id ): array {
        $v = get_post_meta( $event_id, '_gfoss_iscritti', true );
        return is_array( $v ) ? array_map( 'intval', $v ) : [];
    }

    public static function columns( array $cols ): array {
        $new = [];
        foreach ( $cols as $k => $v ) {
            $new[ $k ] = $v;
            if ( $k === 'title' ) { $new['gf_ev_data'] = 'Data'; $new['gf_ev_iscr'] = 'Iscritti'; }
        }
        return $new;
    }

    public static function column_value( string $col, int $post_id ): void {
        if ( $col === 'gf_ev_data' ) {
            $d = (string) get_post_meta( $post_id, '_gf_ev_data', true );
            echo $d ? esc_html( date_i18n( 'd/m/Y H:i', strtotime( $d ) ) ) : '—';
        }
        if ( $col === 'gf_ev_iscr' ) {
            echo esc_html( (string) count( self::iscritti( $post_id ) ) );
        }
    }

    // ---------------------------------------------------------------------

    public static function handle_iscrizione(): void {
        if ( ! is_user_logged_in() ) { wp_die( 'login richiesto', 403 ); }
        $event_id = (int) ( $_POST['evento'] ?? 0 );
        $azione   = sanitize_key( (string) ( $_POST['azione'] ?? 'iscrivi' ) );
        check_admin_referer( 'gfoss_evento_' . $event_id );

        $post = get_post( $event_id );
        $back = wp_get_referer() ?: home_url( '/' );
        // Solo eventi pubblicati: niente bozze o eventi nel cestino.
        if ( ! $post || $post->post_type !== self::CPT || $post->post_status !== 'publish' ) {
            wp_safe_redirect( add_query_arg( 'ev', 'errore', $back ) ); exit;
        }
        // Solo soci in regola con la quota (prima bastava avere il ruolo di socio).
        $uid = get_current_user_id();
        if ( ! gfoss_members_is_socio( $uid )
            || ! in_array( Quote::status_for( $uid, (int) current_time( 'Y' ) ), [ 'paid', 'expiring' ], true ) ) {
            wp_safe_redirect( add_query_arg( 'ev', 'nonsocio', $back ) ); exit;
        }

        // Iscrizione sotto lock: senza, richieste simultanee superavano il limite di posti.
        global $wpdb;
        $lock = 'gfoss_evento_' . $event_id;
        if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
            wp_safe_redirect( add_query_arg( 'ev', 'errore', $back ) ); exit;
        }
        wp_cache_delete( $event_id, 'post_meta' );
        $esito = self::apply_iscrizione( $event_id, $uid, $azione );
        $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );

        wp_safe_redirect( add_query_arg( 'ev', $esito, $back ) ); exit;
    }

    /** Iscrive o cancella il socio e ritorna l'esito da mostrare. */
    private static function apply_iscrizione( int $event_id, int $uid, string $azione ): string {
        $ids = self::iscritti( $event_id );
        if ( $azione === 'annulla' ) {
            update_post_meta( $event_id, '_gfoss_iscritti', array_values( array_diff( $ids, [ $uid ] ) ) );
            return 'annullato';
        }
        if ( in_array( $uid, $ids, true ) ) { return 'iscritto'; }

        $scad = (string) get_post_meta( $event_id, '_gf_ev_scadenza', true );
        if ( $scad && $scad . ' 23:59:59' < current_time( 'mysql' ) ) { return 'scaduto'; }

        $posti = (int) get_post_meta( $event_id, '_gf_ev_posti', true );
        if ( $posti > 0 && count( $ids ) >= $posti ) { return 'completo'; }

        $ids[] = $uid;
        update_post_meta( $event_id, '_gfoss_iscritti', $ids );
        return 'iscritto';
    }

    public static function shortcode( $atts = [] ): string {
        // ambito="qgis": solo gli eventi QGIS Italia. Senza attributo tutti, con badge.
        $atts = shortcode_atts( [ 'ambito' => '' ], (array) $atts, 'gfoss_eventi' );
        $only_qgis = $atts['ambito'] === Qgis::AMBITO;
        $now = time();
        $args = [
            'post_type'      => self::CPT,
            'posts_per_page' => -1,
            'post_status'    => 'publish',
            'meta_key'       => '_gf_ev_data',
            'orderby'        => 'meta_value',
            'order'          => 'ASC',
        ];
        $events = get_posts( $args );
        if ( $only_qgis ) {
            $events = array_filter( $events, static fn( $e ) => self::ambito( $e->ID ) === Qgis::AMBITO );
        }
        // Eventi futuri o in corso: resta visibile fino alla fine (per i multi-giorno).
        $events = array_filter( $events, static function ( $e ) use ( $now ) {
            $d   = (string) get_post_meta( $e->ID, '_gf_ev_data', true );
            $end = (string) get_post_meta( $e->ID, '_gf_ev_data_fine', true );
            if ( ! $d ) { return true; }
            $ref = $end ? strtotime( $end ) : strtotime( $d );
            return $ref >= $now - DAY_IN_SECONDS;
        } );

        $uid    = get_current_user_id();
        $is_soc = $uid && gfoss_members_is_socio( $uid );
        $msg    = isset( $_GET['ev'] ) ? sanitize_key( (string) $_GET['ev'] ) : '';

        ob_start();
        echo '<div class="gf-eventi">';

        if ( $msg ) {
            $notes = [
                'iscritto'  => [ 'ok',   'Iscrizione registrata. A presto!' ],
                'annullato' => [ 'warn', 'Iscrizione annullata.' ],
                'completo'  => [ 'warn', 'Posti esauriti per questo evento.' ],
                'scaduto'   => [ 'warn', 'Le iscrizioni per questo evento sono chiuse.' ],
                'nonsocio'  => [ 'warn', 'Solo i soci in regola possono iscriversi.' ],
                'errore'    => [ 'warn', 'Evento non trovato.' ],
            ];
            if ( isset( $notes[ $msg ] ) ) {
                echo '<div class="gf-card gf-card--' . esc_attr( $notes[ $msg ][0] ) . '">' . esc_html( $notes[ $msg ][1] ) . '</div>';
            }
        }

        if ( ! $events ) {
            echo '<p class="gf-muted">Nessun evento in programma al momento.</p></div>';
            return ob_get_clean();
        }

        foreach ( $events as $e ) {
            $d     = (string) get_post_meta( $e->ID, '_gf_ev_data', true );
            $fine  = (string) get_post_meta( $e->ID, '_gf_ev_data_fine', true );
            $luogo = (string) get_post_meta( $e->ID, '_gf_ev_luogo', true );
            $indir = (string) get_post_meta( $e->ID, '_gf_ev_indirizzo', true );
            $url   = (string) get_post_meta( $e->ID, '_gf_ev_url', true );
            $ids   = self::iscritti( $e->ID );
            $posti = (int) get_post_meta( $e->ID, '_gf_ev_posti', true );
            $iscr  = in_array( $uid, $ids, true );
            $when  = self::format_date( $d, $fine );

            echo '<article class="gf-evento">';
            echo '<h3>' . ( ! $only_qgis && self::ambito( $e->ID ) === Qgis::AMBITO ? '<span class="gf-badge gf-badge--qgis">QGIS Italia</span> ' : '' ) . esc_html( $e->post_title ) . '</h3>';
            echo '<p class="gf-evento__meta">';
            if ( $when )  { echo '📅 ' . esc_html( $when ) . ' '; }
            if ( $luogo ) { echo '&nbsp; 📍 ' . esc_html( $luogo ) . ( $indir ? ', ' . esc_html( $indir ) : '' ); }
            echo '</p>';
            if ( $e->post_content ) {
                echo '<div class="gf-evento__desc">' . wp_kses_post( wpautop( $e->post_content ) ) . '</div>';
            }
            if ( $url ) {
                echo '<p><a class="gf-btn gf-btn--ghost" href="' . esc_url( $url ) . '" target="_blank" rel="noopener">Sito dell\'evento →</a></p>';
            }
            if ( $posti > 0 ) {
                echo '<p class="gf-muted">' . esc_html( count( $ids ) ) . ' / ' . esc_html( (string) $posti ) . ' iscritti</p>';
            }

            if ( $is_soc ) {
                echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
                wp_nonce_field( 'gfoss_evento_' . $e->ID );
                echo '<input type="hidden" name="action" value="gfoss_evento_iscrizione">';
                echo '<input type="hidden" name="evento" value="' . (int) $e->ID . '">';
                if ( $iscr ) {
                    echo '<input type="hidden" name="azione" value="annulla">';
                    echo '<button class="gf-btn gf-btn--ghost" type="submit">Annulla iscrizione</button>';
                } else {
                    echo '<input type="hidden" name="azione" value="iscrivi">';
                    echo '<button class="gf-btn gf-btn--orange" type="submit">Iscriviti</button>';
                }
                echo '</form>';
            } elseif ( ! $uid ) {
                echo '<p><a href="' . esc_url( wp_login_url( get_permalink() ) ) . '">Accedi come socio per iscriverti</a></p>';
            }
            echo '</article>';
        }
        echo '</div>';
        return ob_get_clean();
    }
}
