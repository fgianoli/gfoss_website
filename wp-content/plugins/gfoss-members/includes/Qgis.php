<?php
namespace GFOSS_Members;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * QGIS Italia: gruppo di lavoro interno a GFOSS.it con il proprio PSC
 * (Project Steering Committee).
 *
 * Modello
 *   - Ne fanno parte solo soci GFOSS. Due ruoli WordPress, da cumulare a quello
 *     di socio: "Membro QGIS Italia" (gruppo) e "PSC QGIS Italia" (comitato).
 *   - Accesso alle aree riservate solo se il socio è in regola con la quota,
 *     come per il resto del sito: un ruolo senza quota non apre nulla.
 *   - Il PSC gestisce i contenuti della sezione: news, documenti, campagne di
 *     crowdfunding, eventi, votazioni del PSC e composizione del gruppo.
 *   - La composizione del PSC la decide il Direttivo (CAP_MANAGE_SOCI), non il
 *     PSC stesso: un membro del PSC non può togliere o nominare colleghi.
 *
 * Questa classe tiene ruoli, capability, CPT delle news, elenco membri e la
 * console del PSC. Documenti, campagne, eventi e votazioni riusano i moduli
 * esistenti con un "ambito" (vedi AMBITO e le classi Doc_Riservato, Progetti,
 * Eventi, Votazioni).
 *
 * Shortcode
 *   [gfoss_qgis_psc]      elenco pubblico dei membri del PSC
 *   [gfoss_qgis_news]     ultime news QGIS Italia (attributo n, default 6)
 *   [gfoss_qgis_area]     area riservata del gruppo (documenti e link)
 *   [gfoss_qgis_console]  console del PSC con tutti gli strumenti
 *   [gfoss_qgis_membri]   gestione dei membri del gruppo
 *   [gfoss_qgis_testo]    un testo della pagina pubblica (attributo blocco)
 *   [gfoss_qgis_testi]    editor dei testi della pagina pubblica, per il PSC
 */
class Qgis {

    public const ROLE_MEMBER = 'gfoss_qgis';
    public const ROLE_PSC    = 'gfoss_qgis_psc';

    /** Legge i contenuti riservati al gruppo. */
    public const CAP_READ   = 'gfoss_qgis_read';
    /** Gestisce la sezione (capability del PSC). */
    public const CAP_MANAGE = 'gfoss_qgis_manage';

    /** Valore di "ambito" usato su documenti, progetti ed eventi. */
    public const AMBITO = 'qgis';

    public const NEWS_CPT = 'gfoss_qgis_news';

    /** Opzione con gli ID delle pagine della sezione, scritta da seed-pages.php. */
    public const OPT_PAGES = 'gfoss_qgis_pages';

    /**
     * Opzione con i testi della pagina pubblica scritti dal PSC. Stanno fuori
     * dal contenuto della pagina, così seed-pages.php non li sovrascrive.
     */
    public const OPT_TESTI = 'gfoss_qgis_testi';

    /** Blocchi di testo modificabili: chiave => [etichetta, testo di partenza]. */
    private const TESTI = [
        'intro' => [ 'Presentazione', '<p>QGIS Italia è il gruppo di lavoro di GFOSS.it APS dedicato a QGIS: promuove il software in Italia, ne cura la comunità degli utenti e sostiene lo sviluppo con campagne di raccolta fondi.</p>' ],
        'psc'   => [ 'Il PSC',        '<p>Il Project Steering Committee coordina le attività del gruppo.</p>' ],
    ];

    public static function init(): void {
        add_action( 'init', [ __CLASS__, 'register_cpt' ] );
        add_filter( 'get_the_archive_title', [ __CLASS__, 'archive_title' ] );

        add_shortcode( 'gfoss_qgis_psc',     [ __CLASS__, 'shortcode_psc' ] );
        add_shortcode( 'gfoss_qgis_news',    [ __CLASS__, 'shortcode_news' ] );
        add_shortcode( 'gfoss_qgis_area',    [ __CLASS__, 'shortcode_area' ] );
        add_shortcode( 'gfoss_qgis_console', [ __CLASS__, 'shortcode_console' ] );
        add_shortcode( 'gfoss_qgis_membri',  [ __CLASS__, 'shortcode_membri' ] );
        add_shortcode( 'gfoss_qgis_testo',   [ __CLASS__, 'shortcode_testo' ] );
        add_shortcode( 'gfoss_qgis_testi',   [ __CLASS__, 'shortcode_testi' ] );

        add_action( 'admin_post_gfoss_qgis_membro', [ __CLASS__, 'handle_membro' ] );
        add_action( 'admin_post_gfoss_qgis_testi',  [ __CLASS__, 'handle_testi' ] );

        // Senza quota in regola le capability QGIS si spengono anche in wp-admin.
        add_filter( 'user_has_cap', [ __CLASS__, 'filter_caps' ], 10, 4 );
    }

    /** Esito di in_regola() per utente, memorizzato per la durata della richiesta. */
    private static array $regola_cache = [];

    /**
     * Filtro user_has_cap: toglie le capability QGIS Italia a chi non è in regola
     * con la quota (gli amministratori del sito restano esclusi dal controllo).
     */
    public static function filter_caps( array $allcaps, array $caps, array $args, $user ): array {
        if ( empty( $allcaps[ self::CAP_READ ] ) || ! empty( $allcaps['manage_options'] ) ) { return $allcaps; }
        $uid = (int) ( $user->ID ?? 0 );
        if ( ! isset( self::$regola_cache[ $uid ] ) ) {
            self::$regola_cache[ $uid ] = self::in_regola( $uid );
        }
        if ( ! self::$regola_cache[ $uid ] ) {
            foreach ( array_keys( self::caps_psc() ) as $c ) {
                if ( $c !== 'read' ) { unset( $allcaps[ $c ] ); }
            }
        }
        return $allcaps;
    }

    // ------------------------------------------------------------------
    // Ruoli e capability
    // ------------------------------------------------------------------

    /** Capability del CPT delle news (capability_type qgis_news / qgis_news_items). */
    private static function caps_news(): array {
        $caps = [];
        foreach ( [ 'edit', 'edit_others', 'publish', 'read_private', 'delete', 'delete_others', 'delete_published', 'delete_private', 'edit_published', 'edit_private' ] as $p ) {
            $caps[ $p . '_qgis_news_items' ] = true;
        }
        return $caps;
    }

    public static function caps_member(): array {
        return [ 'read' => true, self::CAP_READ => true ];
    }

    public static function caps_psc(): array {
        return array_merge( self::caps_member(), [ self::CAP_MANAGE => true ], self::caps_news() );
    }

    // ------------------------------------------------------------------
    // Appartenenza
    // ------------------------------------------------------------------

    /** Socio in regola con la quota dell'anno. */
    public static function in_regola( int $uid ): bool {
        return $uid > 0 && gfoss_members_is_socio( $uid )
            && in_array( Quote::status_for( $uid, (int) current_time( 'Y' ) ), [ 'paid', 'expiring' ], true );
    }

    /** Ha uno dei ruoli QGIS Italia (anche se non in regola). */
    public static function has_member_role( int $uid ): bool {
        $u = get_userdata( $uid );
        return $u && array_intersect( [ self::ROLE_MEMBER, self::ROLE_PSC ], (array) $u->roles );
    }

    public static function has_psc_role( int $uid ): bool {
        $u = get_userdata( $uid );
        return $u && in_array( self::ROLE_PSC, (array) $u->roles, true );
    }

    /** Membro attivo del gruppo: ruolo QGIS Italia + quota in regola. */
    public static function is_member( int $uid ): bool {
        return self::has_member_role( $uid ) && self::in_regola( $uid );
    }

    /** Membro attivo del PSC: ruolo PSC + quota in regola. */
    public static function is_psc( int $uid ): bool {
        return self::has_psc_role( $uid ) && self::in_regola( $uid );
    }

    /** L'utente corrente gestisce la sezione (PSC attivo o amministratore del sito). */
    public static function can_manage(): bool {
        return is_user_logged_in() && ( self::is_psc( get_current_user_id() ) || current_user_can( 'manage_options' ) );
    }

    /** L'utente corrente decide la composizione del PSC (Consiglio Direttivo e segreteria). */
    public static function can_set_psc(): bool {
        // Il ruolo PSC dà solo capability della sezione QGIS: basta la gestione soci
        // (direttivo e segreteria), senza promote_users riservato agli amministratori.
        return current_user_can( Roles::CAP_MANAGE_SOCI );
    }

    /** @return \WP_User[] membri del gruppo (PSC compreso), in ordine di nome. */
    public static function members(): array {
        return get_users( [ 'role__in' => [ self::ROLE_MEMBER, self::ROLE_PSC ], 'orderby' => 'display_name' ] );
    }

    /** @return \WP_User[] membri del PSC. */
    public static function psc_members(): array {
        return get_users( [ 'role' => self::ROLE_PSC, 'orderby' => 'display_name' ] );
    }

    /** URL di una pagina della sezione (chiave di OPT_PAGES), '' se non esiste. */
    public static function page_url( string $key ): string {
        $pages = (array) get_option( self::OPT_PAGES, [] );
        $id    = (int) ( $pages[ $key ] ?? 0 );
        return ( $id && get_post_status( $id ) === 'publish' ) ? (string) get_permalink( $id ) : '';
    }

    // ------------------------------------------------------------------
    // News
    // ------------------------------------------------------------------

    public static function register_cpt(): void {
        register_post_type( self::NEWS_CPT, [
            'labels' => [
                'name'          => 'News QGIS Italia',
                'singular_name' => 'News QGIS Italia',
                'add_new'       => 'Aggiungi news',
                'add_new_item'  => 'Nuova news QGIS Italia',
                'edit_item'     => 'Modifica news',
                'menu_name'     => 'News QGIS Italia',
            ],
            'public'          => true,
            'show_ui'         => true,
            'show_in_menu'    => 'gfoss-associazione',
            'show_in_rest'    => false,
            'has_archive'     => 'qgis-italia/news',
            'rewrite'         => [ 'slug' => 'qgis-italia/news', 'with_front' => false ],
            'capability_type' => [ 'qgis_news', 'qgis_news_items' ],
            'map_meta_cap'    => true,
            'supports'        => [ 'title', 'editor', 'thumbnail', 'excerpt' ],
            'menu_icon'       => 'dashicons-megaphone',
        ] );
    }

    /** Titolo dell'archivio /qgis-italia/news/ senza il prefisso "Archivi:". */
    public static function archive_title( string $title ): string {
        return is_post_type_archive( self::NEWS_CPT ) ? 'News QGIS Italia' : $title;
    }

    public static function shortcode_news( $atts = [] ): string {
        $atts  = shortcode_atts( [ 'n' => 6 ], $atts, 'gfoss_qgis_news' );
        $posts = get_posts( [ 'post_type' => self::NEWS_CPT, 'post_status' => 'publish', 'numberposts' => max( 1, (int) $atts['n'] ) ] );
        if ( ! $posts ) { return '<p class="gf-muted">Nessuna news pubblicata.</p>'; }

        $out = '<div class="news-grid gf-qgis-news">';
        foreach ( $posts as $p ) {
            $out .= '<article class="news-card">';
            if ( has_post_thumbnail( $p ) ) {
                $out .= '<a class="news-card__media" href="' . esc_url( get_permalink( $p ) ) . '">' . get_the_post_thumbnail( $p, 'medium_large' ) . '</a>';
            }
            $out .= '<div class="news-card__body"><p class="news-card__date">' . esc_html( get_the_date( '', $p ) ) . '</p>'
                  . '<h3 class="news-card__title"><a href="' . esc_url( get_permalink( $p ) ) . '">' . esc_html( get_the_title( $p ) ) . '</a></h3>'
                  . '<p class="news-card__excerpt">' . esc_html( get_the_excerpt( $p ) ) . '</p></div></article>';
        }
        $out .= '</div>';
        $out .= '<p><a class="gf-btn gf-btn--ghost" href="' . esc_url( (string) get_post_type_archive_link( self::NEWS_CPT ) ) . '">Tutte le news QGIS Italia →</a></p>';
        return $out;
    }

    // ------------------------------------------------------------------
    // Pagina pubblica: membri del PSC
    // ------------------------------------------------------------------

    public static function shortcode_psc(): string {
        // In pagina pubblica compaiono solo i membri del PSC in regola.
        $psc = array_filter( self::psc_members(), static fn( $u ) => self::in_regola( (int) $u->ID ) );
        if ( ! $psc ) { return '<p class="gf-muted">La composizione del PSC sarà pubblicata a breve.</p>'; }
        $out = '<ul class="gf-qgis-psc">';
        foreach ( $psc as $u ) {
            $citta = (string) get_user_meta( $u->ID, 'gf_citta', true );
            $out  .= '<li><strong>' . esc_html( $u->display_name ) . '</strong>' . ( $citta !== '' ? ' <span class="gf-muted">· ' . esc_html( $citta ) . '</span>' : '' ) . '</li>';
        }
        return $out . '</ul>';
    }

    // ------------------------------------------------------------------
    // Area riservata del gruppo
    // ------------------------------------------------------------------

    /** Messaggio di accesso negato coerente per tutta la sezione ('' se l'accesso c'è). */
    public static function gate( bool $psc_only = false ): string {
        if ( ! is_user_logged_in() ) {
            return '<div class="gf-card gf-card--warn">Area riservata ai membri di QGIS Italia. <a href="' . esc_url( wp_login_url( (string) get_permalink() ) ) . '">Accedi</a>.</div>';
        }
        $uid = get_current_user_id();
        if ( current_user_can( 'manage_options' ) ) { return ''; }
        if ( $psc_only ? ! self::has_psc_role( $uid ) : ! self::has_member_role( $uid ) ) {
            return '<div class="gf-card gf-card--warn">' . ( $psc_only ? 'Sezione riservata al PSC di QGIS Italia.' : 'Sezione riservata ai membri di QGIS Italia. Per entrare nel gruppo scrivi al PSC.' ) . '</div>';
        }
        if ( ! self::in_regola( $uid ) ) {
            return '<div class="gf-card gf-card--warn">L\'accesso richiede la quota associativa GFOSS in regola per il ' . esc_html( current_time( 'Y' ) ) . '. <a href="' . esc_url( home_url( '/area-soci/' ) ) . '">Vai all\'area soci per rinnovare</a>.</div>';
        }
        return '';
    }

    public static function shortcode_area(): string {
        $deny = self::gate();
        if ( $deny !== '' ) { return $deny; }

        $links = [];
        if ( ( $u = self::page_url( 'votazioni' ) ) && ( self::is_psc( get_current_user_id() ) || current_user_can( 'manage_options' ) ) ) {
            $links[] = '<a class="gf-btn gf-btn--ghost" href="' . esc_url( $u ) . '">🗳️ Votazioni del PSC</a>';
        }
        if ( ( $u = self::page_url( 'console' ) ) && self::can_manage() ) {
            $links[] = '<a class="gf-btn gf-btn--primary" href="' . esc_url( $u ) . '">⚙️ Console del PSC</a>';
        }

        $out  = '<div class="gf-area gf-qgis-area">';
        $out .= '<header class="gf-area__head"><div><p class="gf-area__eyebrow">QGIS Italia</p><h1 class="gf-area__title">Area riservata del gruppo</h1>'
              . '<p class="gf-area__sub">Documenti di lavoro del gruppo e del PSC.</p></div>'
              . ( $links ? '<div class="gf-actions">' . implode( ' ', $links ) . '</div>' : '' ) . '</header>';
        $out .= Doc_Riservato::shortcode( [ 'ambito' => self::AMBITO ] );
        return $out . '</div>';
    }

    // ------------------------------------------------------------------
    // Console del PSC
    // ------------------------------------------------------------------

    public static function shortcode_console(): string {
        if ( ! self::can_manage() ) {
            $deny = self::gate( true );
            return $deny !== '' ? $deny : '<div class="gf-card gf-card--warn">Sezione riservata al PSC di QGIS Italia.</div>';
        }

        $tools = [
            [ 'scrivi-news', '✍️', 'Scrivi una news',    'Pubblica nella sezione News QGIS Italia.' ],
            [ 'documenti',   '📄', 'Documenti',          'Carica documenti per il gruppo o solo per il PSC.' ],
            [ 'campagne',    '💶', 'Campagne di crowdfunding', 'Crea e segui le raccolte fondi QGIS Italia.' ],
            [ 'eventi',      '📅', 'Eventi',             'QGIS Day, incontri utenti, workshop.' ],
            [ 'votazioni',   '🗳️', 'Votazioni del PSC',  'Delibere ed elezioni riservate al PSC.' ],
            [ 'membri',      '👥', 'Membri del gruppo',  'Scegli quali soci fanno parte di QGIS Italia.' ],
            [ 'testi',       '📝', 'Testi della pagina', 'Modifica la presentazione pubblica di QGIS Italia.' ],
        ];
        $members = self::members();
        $psc     = array_filter( $members, static fn( $u ) => in_array( self::ROLE_PSC, (array) $u->roles, true ) );
        $active  = array_filter( $members, static fn( $u ) => self::in_regola( (int) $u->ID ) );
        $news    = (int) wp_count_posts( self::NEWS_CPT )->publish;

        ob_start();
        echo '<div class="gf-area gf-console">';
        echo '<header class="gf-area__head"><div><p class="gf-area__eyebrow">QGIS Italia</p><h1 class="gf-area__title">Console del PSC</h1><p class="gf-area__sub">Tutti gli strumenti della sezione QGIS Italia.</p></div></header>';
        echo '<div class="gf-kpis">';
        foreach ( [ [ count( $members ), 'Membri del gruppo', '#1A6FA0' ], [ count( $active ), 'In regola con la quota', '#5DA34D' ], [ count( $psc ), 'Membri del PSC', '#B26A00' ], [ $news, 'News pubblicate', '#4A5C6A' ] ] as $k ) {
            echo '<div class="gf-kpi"><div class="gf-kpi__num" style="color:' . esc_attr( $k[2] ) . '">' . (int) $k[0] . '</div><div class="gf-kpi__lbl">' . esc_html( $k[1] ) . '</div></div>';
        }
        echo '</div>';
        echo '<section class="gf-card"><h2 style="margin-top:0">Strumenti</h2><div class="gf-tools">';
        foreach ( $tools as [ $key, $ico, $lbl, $desc ] ) {
            $url = self::page_url( $key );
            if ( $url === '' ) { continue; }
            echo '<a class="gf-tool" href="' . esc_url( $url ) . '"><span class="gf-tool__ico" aria-hidden="true">' . $ico . '</span><span class="gf-tool__txt"><strong>' . esc_html( $lbl ) . '</strong><small>' . esc_html( $desc ) . '</small></span></a>';
        }
        echo '</div></section></div>';
        return (string) ob_get_clean();
    }

    // ------------------------------------------------------------------
    // Gestione membri
    // ------------------------------------------------------------------

    /* ------------------------------------------------------------------ */
    /*  Testi della pagina pubblica                                        */
    /* ------------------------------------------------------------------ */

    /** Testo di un blocco: quello salvato dal PSC, altrimenti quello di partenza. */
    public static function testo( string $key ): string {
        if ( ! isset( self::TESTI[ $key ] ) ) { return ''; }
        $saved = (array) get_option( self::OPT_TESTI, [] );
        return isset( $saved[ $key ] ) ? (string) $saved[ $key ] : self::TESTI[ $key ][1];
    }

    /** [gfoss_qgis_testo blocco="intro"]: stampa un blocco di testo della pagina. */
    public static function shortcode_testo( $atts = [] ): string {
        $a = shortcode_atts( [ 'blocco' => 'intro' ], $atts, 'gfoss_qgis_testo' );
        return '<div class="gf-qgis-testo">' . wp_kses_post( wpautop( self::testo( sanitize_key( $a['blocco'] ) ) ) ) . '</div>';
    }

    /** [gfoss_qgis_testi]: editor dei testi, riservato al PSC (e agli amministratori). */
    public static function shortcode_testi(): string {
        if ( ! self::can_manage() ) {
            $deny = self::gate( true );
            return $deny !== '' ? $deny : '<div class="gf-card gf-card--warn">Sezione riservata al PSC di QGIS Italia.</div>';
        }
        $msg = sanitize_key( (string) ( $_GET['msg'] ?? '' ) );

        ob_start();
        echo '<div class="gf-area">';
        echo '<header class="gf-area__head"><div><p class="gf-area__eyebrow">QGIS Italia</p><h1 class="gf-area__title">Testi della pagina</h1><p class="gf-area__sub">Le modifiche compaiono subito su <a href="' . esc_url( self::page_url( 'home' ) ) . '">la pagina pubblica di QGIS Italia</a>.</p></div></header>';
        if ( $msg === 'saved' ) {
            echo '<div class="gf-card gf-card--ok" role="status">Testi salvati.</div>';
        }
        echo '<form class="gf-card" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        echo '<input type="hidden" name="action" value="gfoss_qgis_testi">';
        wp_nonce_field( 'gfoss_qgis_testi' );
        foreach ( self::TESTI as $key => [ $label ] ) {
            echo '<h2 style="margin-top:0">' . esc_html( $label ) . '</h2>';
            wp_editor( self::testo( $key ), 'qgis_testo_' . $key, [
                'textarea_name' => 'testi[' . $key . ']',
                'media_buttons' => false,
                'teeny'         => true,
                'textarea_rows' => 8,
            ] );
            echo '<p></p>';
        }
        echo '<p><button type="submit" class="gf-btn gf-btn--primary">Salva i testi</button></p>';
        echo '</form></div>';
        return (string) ob_get_clean();
    }

    /** Salva i testi della pagina pubblica, filtrati con wp_kses_post. */
    public static function handle_testi(): void {
        if ( ! self::can_manage() ) { wp_die( 'Permesso negato.', 403 ); }
        check_admin_referer( 'gfoss_qgis_testi' );
        $in    = (array) wp_unslash( $_POST['testi'] ?? [] );
        $testi = [];
        foreach ( array_keys( self::TESTI ) as $key ) {
            $testi[ $key ] = wp_kses_post( (string) ( $in[ $key ] ?? '' ) );
        }
        update_option( self::OPT_TESTI, $testi, false );
        self::back( 'saved' );
    }

    /**
     * Aggiunge o toglie un socio dal gruppo, o dal PSC.
     *   op=add      il PSC aggiunge un socio al gruppo
     *   op=remove   il PSC toglie un membro (non un membro del PSC)
     *   op=psc_on / psc_off   solo il Direttivo (can_set_psc)
     */
    public static function handle_membro(): void {
        if ( ! self::can_manage() && ! self::can_set_psc() ) { wp_die( 'Permesso negato.', 403 ); }
        check_admin_referer( 'gfoss_qgis_membro' );
        $uid = (int) ( $_POST['user_id'] ?? 0 );
        $op  = sanitize_key( (string) ( $_POST['op'] ?? '' ) );
        $u   = $uid ? get_userdata( $uid ) : null;
        if ( ! $u || ! gfoss_members_is_socio( $uid ) ) { self::back( 'nosocio' ); }

        switch ( $op ) {
            case 'add':
                if ( ! self::can_manage() && ! self::can_set_psc() ) { self::back( 'no' ); }
                $u->add_role( self::ROLE_MEMBER );
                self::back( 'added' );
            case 'remove':
                // Un membro del PSC lo toglie solo chi decide la composizione del PSC.
                if ( in_array( self::ROLE_PSC, (array) $u->roles, true ) && ! self::can_set_psc() ) { self::back( 'psc_no' ); }
                $u->remove_role( self::ROLE_MEMBER );
                $u->remove_role( self::ROLE_PSC );
                self::back( 'removed' );
            case 'psc_on':
                if ( ! self::can_set_psc() ) { self::back( 'psc_no' ); }
                $u->add_role( self::ROLE_MEMBER );
                $u->add_role( self::ROLE_PSC );
                self::back( 'psc_set' );
            case 'psc_off':
                if ( ! self::can_set_psc() ) { self::back( 'psc_no' ); }
                $u->remove_role( self::ROLE_PSC );
                self::back( 'psc_unset' );
        }
        self::back( 'no' );
    }

    private static function back( string $msg ): void {
        $url = wp_get_referer() ?: home_url( '/' );
        wp_safe_redirect( add_query_arg( 'msg', $msg, remove_query_arg( 'msg', $url ) ) );
        exit;
    }

    public static function shortcode_membri(): string {
        if ( ! self::can_manage() && ! self::can_set_psc() ) {
            $deny = self::gate( true );
            return $deny !== '' ? $deny : '<div class="gf-card gf-card--warn">Sezione riservata al PSC di QGIS Italia.</div>';
        }
        $set_psc = self::can_set_psc();
        $action  = esc_url( admin_url( 'admin-post.php' ) );
        $nonce   = wp_nonce_field( 'gfoss_qgis_membro', '_wpnonce', true, false );
        $msg     = sanitize_key( (string) ( $_GET['msg'] ?? '' ) );
        $notes   = [
            'added'     => [ 'success', 'Socio aggiunto al gruppo QGIS Italia.' ],
            'removed'   => [ 'success', 'Socio tolto dal gruppo.' ],
            'psc_set'   => [ 'success', 'Socio nominato nel PSC.' ],
            'psc_unset' => [ 'success', 'Socio tolto dal PSC (resta nel gruppo).' ],
            'psc_no'    => [ 'warn',    'La composizione del PSC la decide il Consiglio Direttivo.' ],
            'nosocio'   => [ 'warn',    'Si possono aggiungere solo soci GFOSS.' ],
            'no'        => [ 'warn',    'Operazione non consentita.' ],
        ];

        $members = self::members();
        $ids     = array_map( static fn( $u ) => (int) $u->ID, $members );
        $soci    = get_users( [ 'role__in' => Votazioni::ROLES, 'exclude' => $ids ?: [ 0 ], 'orderby' => 'display_name' ] );

        $btn = static function ( int $uid, string $op, string $label, string $confirm = '' ) use ( $action, $nonce ): string {
            $on = $confirm !== '' ? ' onsubmit="return confirm(\'' . esc_js( $confirm ) . '\')"' : '';
            return '<form method="post" action="' . $action . '" style="display:inline"' . $on . '>' . $nonce
                . '<input type="hidden" name="action" value="gfoss_qgis_membro"><input type="hidden" name="op" value="' . esc_attr( $op ) . '">'
                . '<input type="hidden" name="user_id" value="' . $uid . '"><button class="gf-btn gf-btn--ghost gf-btn--sm">' . esc_html( $label ) . '</button></form> ';
        };

        ob_start();
        echo '<div class="gf-area gf-vol">';
        echo '<header class="gf-area__head"><div><p class="gf-area__eyebrow">QGIS Italia</p><h1 class="gf-area__title">Membri del gruppo</h1>'
           . '<p class="gf-area__sub">Solo i soci GFOSS possono far parte di QGIS Italia. Chi non è in regola con la quota resta nell\'elenco ma non accede alle aree riservate.</p></div></header>';
        if ( isset( $notes[ $msg ] ) ) { echo '<div class="gf-card gf-card--' . esc_attr( $notes[ $msg ][0] ) . '">' . esc_html( $notes[ $msg ][1] ) . '</div>'; }

        // Aggiunta
        echo '<section class="gf-card"><h2 style="margin-top:0">Aggiungi un socio</h2>';
        if ( ! $soci ) {
            echo '<p class="gf-muted">Tutti i soci fanno già parte del gruppo.</p>';
        } else {
            echo '<form method="post" action="' . $action . '" class="gf-form" style="display:flex;gap:.6rem;flex-wrap:wrap;align-items:end">' . $nonce
               . '<input type="hidden" name="action" value="gfoss_qgis_membro"><input type="hidden" name="op" value="add">'
               . '<label class="gf-field" style="flex:1;min-width:240px"><span class="gf-field__lbl">Socio</span><select name="user_id" required><option value="">— scegli —</option>';
            foreach ( $soci as $s ) {
                $ok = self::in_regola( (int) $s->ID );
                echo '<option value="' . (int) $s->ID . '">' . esc_html( $s->display_name ) . ( $ok ? '' : ' (quota non in regola)' ) . '</option>';
            }
            echo '</select></label><button class="gf-btn gf-btn--primary">Aggiungi al gruppo</button></form>';
        }
        echo '</section>';

        // Elenco
        echo '<section class="gf-card"><h2 style="margin-top:0">Membri (' . count( $members ) . ')</h2>';
        if ( ! $members ) {
            echo '<p class="gf-muted">Il gruppo non ha ancora membri.</p>';
        } else {
            echo '<div class="gf-tablewrap"><table class="gf-table"><thead><tr><th>Socio</th><th>Ruolo</th><th>Quota</th><th></th></tr></thead><tbody>';
            foreach ( $members as $m ) {
                $uid    = (int) $m->ID;
                $is_psc = in_array( self::ROLE_PSC, (array) $m->roles, true );
                $ok     = self::in_regola( $uid );
                echo '<tr><td><strong>' . esc_html( $m->display_name ) . '</strong></td>'
                   . '<td>' . ( $is_psc ? '<span class="chip chip--ok">PSC</span>' : 'Membro' ) . '</td>'
                   . '<td>' . ( $ok ? '<span class="chip chip--ok">In regola</span>' : '<span class="chip chip--warn">Non in regola</span>' ) . '</td><td style="white-space:nowrap">';
                if ( $set_psc ) {
                    echo $is_psc ? $btn( $uid, 'psc_off', 'Togli dal PSC', 'Togliere ' . $m->display_name . ' dal PSC?' ) : $btn( $uid, 'psc_on', 'Nomina nel PSC' );
                }
                if ( ! $is_psc || $set_psc ) {
                    echo $btn( $uid, 'remove', 'Togli dal gruppo', 'Togliere ' . $m->display_name . ' dal gruppo QGIS Italia?' );
                }
                echo '</td></tr>';
            }
            echo '</tbody></table></div>';
            if ( ! $set_psc ) { echo '<p class="gf-muted" style="margin-top:.6rem">La composizione del PSC la decide il Consiglio Direttivo.</p>'; }
        }
        echo '</section></div>';
        return (string) ob_get_clean();
    }
}
