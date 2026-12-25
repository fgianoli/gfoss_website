<?php
namespace GFOSS_Members;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Console front-end delle campagne di crowdfunding.
 * Shortcode [gfoss_gestione_progetti ambito="qgis"].
 *
 *   - ambito="qgis": campagne di QGIS Italia, gestite dal PSC. Il PSC non vede
 *     né modifica le campagne di GFOSS.it.
 *   - senza ambito: tutte le campagne, per la segreteria (CAP_MANAGE_SOCI).
 *
 * Si gestiscono testo, obiettivo, scadenza, stato, immagine, nota "se non
 * raggiunto" e rendicontazione. Le donazioni manuali (bonifico, contanti)
 * restano alla tesoreria in wp-admin, perché entrano in contabilità.
 */
class Progetti_Frontend {

    /** Formati ammessi per l'immagine della campagna. */
    private const IMG_MIMES = [ 'jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp' ];

    public static function init(): void {
        add_shortcode( 'gfoss_gestione_progetti', [ __CLASS__, 'render' ] );
        add_action( 'admin_post_gfoss_progetto_save',   [ __CLASS__, 'handle_save' ] );
        add_action( 'admin_post_gfoss_progetto_delete', [ __CLASS__, 'handle_delete' ] );
    }

    // --- permessi ---------------------------------------------------------

    private static function can( bool $qgis ): bool {
        if ( ! is_user_logged_in() ) { return false; }
        return $qgis ? Qgis::can_manage() : current_user_can( Roles::CAP_MANAGE_SOCI );
    }

    private static function posted_qgis(): bool {
        return sanitize_key( (string) ( $_POST['scope'] ?? '' ) ) === Qgis::AMBITO;
    }

    /** La campagna appartiene a questa console? Il PSC tocca solo quelle QGIS Italia. */
    private static function in_scope( \WP_Post $p, bool $qgis ): bool {
        if ( $p->post_type !== Progetti::CPT ) { return false; }
        return ! $qgis || Progetti::ambito( $p->ID ) === Qgis::AMBITO;
    }

    // --- handler ----------------------------------------------------------

    public static function handle_save(): void {
        $qgis = self::posted_qgis();
        if ( ! self::can( $qgis ) ) { wp_die( 'Permesso negato.', 403 ); }
        check_admin_referer( 'gfoss_progetto_fe' );

        $id    = (int) ( $_POST['progetto_id'] ?? 0 );
        $title = sanitize_text_field( wp_unslash( $_POST['titolo'] ?? '' ) );
        if ( $title === '' ) { self::back( 'err' ); }

        $arr = [
            'post_type'    => Progetti::CPT,
            'post_status'  => ( $_POST['pubblica'] ?? '' ) === '1' ? 'publish' : 'draft',
            'post_title'   => $title,
            'post_content' => wp_kses_post( wp_unslash( $_POST['descrizione'] ?? '' ) ),
        ];
        if ( $id ) {
            $post = get_post( $id );
            if ( ! $post || ! self::in_scope( $post, $qgis ) ) { self::back( 'err' ); }
            $arr['ID'] = $id;
            wp_update_post( $arr );
        } else {
            $id = (int) wp_insert_post( $arr );
            if ( ! $id ) { self::back( 'err' ); }
            // Una campagna creata dalla console del PSC è sempre di QGIS Italia.
            update_post_meta( $id, Progetti::META_AMBITO, $qgis ? Qgis::AMBITO : '' );
        }

        $scad = sanitize_text_field( wp_unslash( $_POST['scadenza'] ?? '' ) );
        update_post_meta( $id, '_gf_pr_obiettivo',    round( max( 0, (float) str_replace( ',', '.', (string) ( $_POST['obiettivo'] ?? 0 ) ) ), 2 ) );
        update_post_meta( $id, '_gf_pr_scadenza',     preg_match( '/^\d{4}-\d{2}-\d{2}$/', $scad ) ? $scad : '' );
        update_post_meta( $id, '_gf_pr_stato',        ( $_POST['stato'] ?? '' ) === 'chiusa' ? 'chiusa' : 'attiva' );
        update_post_meta( $id, '_gf_pr_nota_mancato', sanitize_textarea_field( wp_unslash( $_POST['nota_mancato'] ?? '' ) ) );
        update_post_meta( $id, '_gf_pr_rendiconto',   wp_kses_post( wp_unslash( $_POST['rendiconto'] ?? '' ) ) );

        $img = self::store_image( $id );
        self::back( $img === false ? 'badimg' : 'saved' );
    }

    /**
     * Immagine in evidenza caricata dal form (solo JPG, PNG, WebP). Il PSC non ha
     * upload_files: il controllo dei formati lo fa questa funzione.
     * @return bool|null true caricata, false rifiutata, null nessun file.
     */
    private static function store_image( int $post_id ): ?bool {
        $f = $_FILES['immagine'] ?? null;
        if ( ! $f || (int) ( $f['error'] ?? UPLOAD_ERR_NO_FILE ) === UPLOAD_ERR_NO_FILE ) { return null; }
        if ( (int) $f['error'] !== UPLOAD_ERR_OK ) { return false; }
        $check = wp_check_filetype_and_ext( (string) $f['tmp_name'], (string) $f['name'], self::IMG_MIMES );
        if ( empty( $check['type'] ) || ! in_array( $check['type'], self::IMG_MIMES, true ) ) { return false; }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $att = media_handle_upload( 'immagine', $post_id, [], [ 'test_form' => false, 'mimes' => self::IMG_MIMES ] );
        if ( is_wp_error( $att ) ) { return false; }
        set_post_thumbnail( $post_id, (int) $att );
        return true;
    }

    public static function handle_delete(): void {
        $qgis = self::posted_qgis();
        if ( ! self::can( $qgis ) ) { wp_die( 'Permesso negato.', 403 ); }
        check_admin_referer( 'gfoss_progetto_fe' );
        $post = get_post( (int) ( $_POST['progetto_id'] ?? 0 ) );
        if ( ! $post || ! self::in_scope( $post, $qgis ) ) { self::back( 'err' ); }
        // Una campagna con donazioni non si cestina: va chiusa, i fondi sono in contabilità.
        if ( Donazioni::count_paid( $post->ID ) > 0 ) { self::back( 'hasdon' ); }
        wp_trash_post( $post->ID );
        self::back( 'deleted' );
    }

    private static function back( string $msg ): void {
        $url = wp_get_referer() ?: home_url( '/' );
        wp_safe_redirect( add_query_arg( 'msg', $msg, remove_query_arg( [ 'msg', 'pr_edit', 'pr_don' ], $url ) ) );
        exit;
    }

    // --- render -----------------------------------------------------------

    public static function render( $atts = [] ): string {
        $atts = shortcode_atts( [ 'ambito' => '' ], (array) $atts, 'gfoss_gestione_progetti' );
        $qgis = $atts['ambito'] === Qgis::AMBITO;
        if ( ! self::can( $qgis ) ) {
            return '<div class="gf-card gf-card--warn">' . ( $qgis ? 'Sezione riservata al PSC di QGIS Italia.' : 'Sezione riservata al Consiglio Direttivo.' ) . '</div>';
        }

        $action = esc_url( admin_url( 'admin-post.php' ) );
        $hidden = wp_nonce_field( 'gfoss_progetto_fe', '_wpnonce', true, false )
                . '<input type="hidden" name="scope" value="' . ( $qgis ? Qgis::AMBITO : '' ) . '">';
        $msg    = sanitize_key( (string) ( $_GET['msg'] ?? '' ) );
        $notes  = [
            'saved'   => [ 'success', 'Campagna salvata.' ],
            'deleted' => [ 'success', 'Campagna spostata nel cestino.' ],
            'badimg'  => [ 'warn',    'Campagna salvata, ma l\'immagine non è stata accettata (solo JPG, PNG o WebP).' ],
            'hasdon'  => [ 'warn',    'La campagna ha già ricevuto donazioni: non si può eliminare, impostala come chiusa.' ],
            'err'     => [ 'warn',    'Dati non validi o campagna non trovata.' ],
        ];

        $args = [ 'post_type' => Progetti::CPT, 'numberposts' => 100, 'post_status' => [ 'publish', 'draft' ] ];
        if ( $qgis ) { $args['meta_query'] = [ [ 'key' => Progetti::META_AMBITO, 'value' => Qgis::AMBITO ] ]; }
        $list = get_posts( $args );

        $edit = get_post( (int) ( $_GET['pr_edit'] ?? 0 ) );
        $ed   = ( $edit && self::in_scope( $edit, $qgis ) ) ? $edit : null;
        $m    = static fn( string $k ) => $ed ? (string) get_post_meta( $ed->ID, $k, true ) : '';

        ob_start();
        echo '<div class="gf-area gf-vol">';
        echo '<header class="gf-area__head"><div><p class="gf-area__eyebrow">' . ( $qgis ? 'QGIS Italia · PSC' : 'Consiglio Direttivo' ) . '</p>'
           . '<h1 class="gf-area__title">Campagne di crowdfunding</h1>'
           . '<p class="gf-area__sub">Le donazioni arrivano a GFOSS.it APS' . ( $qgis ? ' e in contabilità sono registrate come «Raccolta fondi QGIS Italia»' : '' ) . '. Le donazioni con bonifico le registra la tesoreria.</p></div></header>';
        if ( isset( $notes[ $msg ] ) ) { echo '<div class="gf-card gf-card--' . esc_attr( $notes[ $msg ][0] ) . '">' . esc_html( $notes[ $msg ][1] ) . '</div>'; }

        // --- form ---
        echo '<section class="gf-card" id="pr-form"><h2 style="margin-top:0">' . ( $ed ? 'Modifica «' . esc_html( $ed->post_title ) . '»' : 'Nuova campagna' ) . '</h2>';
        echo '<form method="post" action="' . $action . '" class="gf-form" enctype="multipart/form-data">' . $hidden . '<input type="hidden" name="action" value="gfoss_progetto_save">';
        if ( $ed ) { echo '<input type="hidden" name="progetto_id" value="' . (int) $ed->ID . '">'; }
        echo '<div class="gf-grid">';
        echo '<label class="gf-field gf-col-2"><span class="gf-field__lbl">Titolo *</span><input type="text" name="titolo" required value="' . ( $ed ? esc_attr( $ed->post_title ) : '' ) . '"></label>';
        echo '<label class="gf-field"><span class="gf-field__lbl">Obiettivo (€)</span><input type="number" name="obiettivo" min="0" step="1" value="' . esc_attr( $m( '_gf_pr_obiettivo' ) ) . '"></label>';
        echo '<label class="gf-field"><span class="gf-field__lbl">Scadenza</span><input type="date" name="scadenza" value="' . esc_attr( $m( '_gf_pr_scadenza' ) ) . '"></label>';
        $stato = $m( '_gf_pr_stato' ) ?: 'attiva';
        echo '<label class="gf-field"><span class="gf-field__lbl">Stato</span><select name="stato"><option value="attiva"' . selected( $stato, 'attiva', false ) . '>Attiva (accetta donazioni)</option><option value="chiusa"' . selected( $stato, 'chiusa', false ) . '>Chiusa</option></select></label>';
        echo '<label class="gf-field"><span class="gf-field__lbl">Immagine <small class="gf-muted">(JPG, PNG, WebP)</small></span><input type="file" name="immagine" accept="image/jpeg,image/png,image/webp"></label>';
        echo '</div>';
        echo '<div class="gf-field gf-news-editor"><span class="gf-field__lbl">Descrizione della campagna</span>';
        wp_editor( $ed ? $ed->post_content : '', 'pr_descrizione', [ 'textarea_name' => 'descrizione', 'media_buttons' => false, 'teeny' => true, 'textarea_rows' => 10 ] );
        echo '</div><div class="gf-grid">';
        echo '<label class="gf-field gf-col-2"><span class="gf-field__lbl">Se l\'obiettivo non è raggiunto</span><textarea name="nota_mancato" rows="2" placeholder="Es. i fondi raccolti saranno destinati al progetto nei limiti del possibile o a finalità analoghe.">' . esc_textarea( $m( '_gf_pr_nota_mancato' ) ) . '</textarea></label>';
        echo '<label class="gf-field gf-col-2"><span class="gf-field__lbl">Rendicontazione <small class="gf-muted">(pubblica, come sono stati usati i fondi)</small></span><textarea name="rendiconto" rows="3">' . esc_textarea( $m( '_gf_pr_rendiconto' ) ) . '</textarea></label>';
        echo '</div>';
        $pub = ! $ed || $ed->post_status === 'publish';
        echo '<label class="gf-check"><input type="checkbox" name="pubblica" value="1"' . checked( $pub, true, false ) . '> Pubblicata sul sito</label>';
        echo '<p class="gf-actions"><button class="gf-btn gf-btn--primary">' . ( $ed ? 'Salva modifiche' : 'Crea campagna' ) . '</button>';
        if ( $ed ) { echo ' <a class="gf-btn gf-btn--ghost" href="' . esc_url( remove_query_arg( [ 'pr_edit', 'msg' ] ) ) . '">Annulla</a>'; }
        echo '</p></form></section>';

        // --- elenco ---
        echo '<section class="gf-card"><h2 style="margin-top:0">Campagne</h2>';
        if ( ! $list ) {
            echo '<p class="gf-muted">Nessuna campagna.</p>';
        } else {
            $show_don = (int) ( $_GET['pr_don'] ?? 0 );
            echo '<div class="gf-tablewrap"><table class="gf-table"><thead><tr><th>Campagna</th><th>Raccolto</th><th>Scadenza</th><th>Stato</th><th></th></tr></thead><tbody>';
            foreach ( $list as $p ) {
                $goal   = Progetti::goal( $p->ID );
                $raised = Donazioni::raised( $p->ID );
                echo '<tr><td>' . ( $qgis ? '' : Progetti::badge( $p->ID ) ) . '<strong>' . esc_html( $p->post_title ) . '</strong>' . ( $p->post_status === 'draft' ? ' <span class="chip chip--warn">Bozza</span>' : '' ) . '</td>'
                   . '<td>' . esc_html( number_format_i18n( $raised, 2 ) ) . ' €' . ( $goal > 0 ? ' / ' . esc_html( number_format_i18n( $goal, 2 ) ) . ' €' : '' ) . ' · ' . (int) Donazioni::count_paid( $p->ID ) . ' don.</td>'
                   . '<td>' . esc_html( Progetti::deadline( $p->ID ) ?: '—' ) . '</td>'
                   . '<td>' . ( Progetti::is_open( $p->ID ) ? '<span class="chip chip--ok">Aperta</span>' : 'Chiusa' ) . '</td><td style="white-space:nowrap">';
                if ( $p->post_status === 'publish' ) { echo '<a class="gf-btn gf-btn--ghost gf-btn--sm" href="' . esc_url( get_permalink( $p ) ) . '">Vedi</a> '; }
                echo '<a class="gf-btn gf-btn--ghost gf-btn--sm" href="' . esc_url( add_query_arg( 'pr_edit', $p->ID, remove_query_arg( 'msg' ) ) ) . '#pr-form">Modifica</a> ';
                echo '<a class="gf-btn gf-btn--ghost gf-btn--sm" href="' . esc_url( add_query_arg( 'pr_don', $p->ID, remove_query_arg( 'msg' ) ) ) . '#pr-don-' . (int) $p->ID . '">Donazioni</a> ';
                echo '<form method="post" action="' . $action . '" style="display:inline" onsubmit="return confirm(\'' . esc_js( 'Cestinare la campagna «' . $p->post_title . '»?' ) . '\')">' . $hidden
                   . '<input type="hidden" name="action" value="gfoss_progetto_delete"><input type="hidden" name="progetto_id" value="' . (int) $p->ID . '"><button class="gf-btn gf-btn--ghost gf-btn--sm">Elimina</button></form>';
                echo '</td></tr>';
                if ( $show_don === (int) $p->ID ) {
                    echo '<tr id="pr-don-' . (int) $p->ID . '"><td colspan="5">' . self::donations_table( $p->ID ) . '</td></tr>';
                }
            }
            echo '</tbody></table></div>';
        }
        echo '</section></div>';
        return (string) ob_get_clean();
    }

    /** Donazioni confermate della campagna, senza email dei donatori. */
    private static function donations_table( int $id ): string {
        $rows = Donazioni::list_for_project( $id );
        if ( ! $rows ) { return '<p class="gf-muted">Nessuna donazione confermata.</p>'; }
        $h = '<table class="gf-table"><thead><tr><th>Data</th><th>Donatore</th><th>Importo</th><th>Metodo</th><th>Nome pubblico</th></tr></thead><tbody>';
        foreach ( $rows as $d ) {
            $h .= '<tr><td>' . esc_html( (string) $d['data_pagamento'] ) . '</td><td>' . esc_html( (string) $d['donatore_nome'] ) . '</td><td>'
                . esc_html( number_format_i18n( (float) $d['importo'], 2 ) ) . ' €</td><td>' . esc_html( (string) $d['metodo'] ) . '</td><td>' . ( $d['mostra_nome'] ? '✓' : '—' ) . '</td></tr>';
        }
        return $h . '</tbody></table>';
    }
}
