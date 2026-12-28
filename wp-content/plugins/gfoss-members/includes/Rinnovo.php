<?php
namespace GFOSS_Members;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Rinnovo quota — regole del calendario, link PayPal e disiscrizione dai promemoria.
 *
 * Calendario del rinnovo per l'anno N:
 *   - dal 1° dicembre di N-1 il socio in regola può versare in anticipo la quota N,
 *     che resta valida dal 1° gennaio al 31 dicembre di N;
 *   - il rinnovo resta possibile fino al termine (31 marzo di N);
 *   - oltre il termine la qualifica di socio decade (vedi Archivio::is_lapsed) e
 *     per rientrare serve una nuova domanda di iscrizione.
 *
 * Il pagamento passa dal bottone PayPal hosted con custom field
 * "renewal_<userid>_<year>", che il listener IPN (Paypal::handle_ipn) riconosce
 * e converte in Quote::mark_paid dopo aver verificato con accetta_pagamento()
 * che il rinnovo sia ancora nei termini.
 */
class Rinnovo {

    /** Giorno (mm-gg) da cui si può versare la quota dell'anno successivo. */
    public const APERTURA_MD = '12-01';

    /** Ultimo giorno utile per rinnovare la quota dell'anno: 31 marzo. */
    public const TERMINE_MESE   = 3;
    public const TERMINE_GIORNO = 31;

    /** User meta: '1' se il socio non vuole i promemoria email di rinnovo. */
    public const META_NO_PROMEMORIA = 'gf_no_promemoria_quota';

    /** Azione admin-post del link di disiscrizione presente nei promemoria. */
    public const ACTION_UNSUB = 'gfoss_promemoria_quota';

    public static function init(): void {
        // Il link arriva via email: deve funzionare anche senza login.
        add_action( 'admin_post_' . self::ACTION_UNSUB,        [ __CLASS__, 'handle_unsub' ] );
        add_action( 'admin_post_nopriv_' . self::ACTION_UNSUB, [ __CLASS__, 'handle_unsub' ] );
    }

    // ------------------------------------------------------------------
    // Calendario
    // ------------------------------------------------------------------

    /** Timestamp dell'ultimo istante utile per rinnovare la quota di $anno (ora del sito). */
    public static function termine_ts( int $anno ): int {
        $d = new \DateTimeImmutable(
            sprintf( '%04d-%02d-%02d 23:59:59', $anno, self::TERMINE_MESE, self::TERMINE_GIORNO ),
            wp_timezone()
        );
        return $d->getTimestamp();
    }

    /** Termine in forma leggibile, es. "31 marzo 2027". */
    public static function termine_label( int $anno ): string {
        // Mese in minuscolo, come si scrive in italiano (wp_date lo restituisce maiuscolo).
        return mb_strtolower( wp_date( 'j F Y', self::termine_ts( $anno ) ) );
    }

    /** Giorni interi che mancano a un termine (0 se è oggi o già passato). */
    public static function giorni_al_termine( int $termine_ts ): int {
        return max( 0, (int) floor( ( $termine_ts - time() ) / DAY_IN_SECONDS ) );
    }

    /**
     * Anno di validità della prima quota di chi viene ammesso oggi: l'anno in
     * corso, oppure quello successivo se l'ammissione avviene dal 1° dicembre
     * (stessa data da cui i soci possono già rinnovare).
     */
    public static function prima_quota_anno(): int {
        $cy = (int) wp_date( 'Y' );
        return wp_date( 'm-d' ) >= self::APERTURA_MD ? $cy + 1 : $cy;
    }

    /**
     * Situazione del rinnovo per un socio, usata dall'area personale.
     *
     * @return array{codice:string,anno:int,termine:int}
     *   codice: 'in_regola'  quota dell'anno pagata, rinnovo non ancora aperto
     *           'anticipo'   in regola e dal 1° dicembre può già pagare l'anno dopo
     *           'rinnovato'  ha già pagato anche l'anno successivo
     *           'da_pagare'  quota dell'anno in corso non versata, ancora nei termini
     *           'decaduto'   termine superato (o socio archiviato): serve nuova iscrizione
     *   anno:    anno della quota a cui si riferisce il codice
     *   termine: timestamp entro cui va pagata la quota di `anno`
     */
    public static function stato( int $uid ): array {
        $cy = (int) wp_date( 'Y' );

        if ( Archivio::is_archived( $uid ) || Archivio::is_lapsed( $uid ) ) {
            return [ 'codice' => 'decaduto', 'anno' => $cy, 'termine' => self::termine_ts( $cy ) ];
        }

        $quota = Quote::get( $uid, $cy );
        if ( ! $quota || $quota['stato'] !== 'paid' ) {
            // Ammesso dal 1° dicembre: la prima quota vale già per l'anno successivo
            // (vedi prima_quota_anno), quindi per l'anno in corso non deve nulla.
            $next = Quote::get( $uid, $cy + 1 );
            if ( $next && $next['stato'] === 'paid' ) {
                return [ 'codice' => 'rinnovato', 'anno' => $cy + 1, 'termine' => self::termine_ts( $cy + 1 ) ];
            }
            // Di norma il termine è il 31 marzo dell'anno in corso. Se è già passato e
            // il socio non risulta decaduto, è stato ammesso in corso d'anno senza
            // quota: per lui vale il termine dell'anno successivo (come is_lapsed).
            $termine = self::termine_ts( $cy );
            if ( time() > $termine ) { $termine = self::termine_ts( $cy + 1 ); }
            return [ 'codice' => 'da_pagare', 'anno' => $cy, 'termine' => $termine ];
        }

        if ( wp_date( 'm-d' ) >= self::APERTURA_MD ) {
            $next    = Quote::get( $uid, $cy + 1 );
            $pagata  = $next && $next['stato'] === 'paid';
            return [ 'codice' => $pagata ? 'rinnovato' : 'anticipo', 'anno' => $cy + 1, 'termine' => self::termine_ts( $cy + 1 ) ];
        }

        return [ 'codice' => 'in_regola', 'anno' => $cy, 'termine' => self::termine_ts( $cy + 1 ) ];
    }

    /**
     * Un pagamento di rinnovo per ($uid, $anno) è nei termini?
     *
     * Usata dal listener IPN prima di registrare la quota: un vecchio link PayPal
     * (email di promemoria) non deve riattivare un socio già decaduto.
     * $tolleranza (secondi) copre il ritardo tra pagamento e notifica PayPal a
     * cavallo del termine.
     */
    public static function accetta_pagamento( int $uid, int $anno, int $tolleranza = 0 ): bool {
        if ( ! gfoss_members_is_socio( $uid ) || Archivio::is_archived( $uid ) ) { return false; }

        $now = time();
        $rif = $now - max( 0, $tolleranza );
        if ( Archivio::is_lapsed( $uid, $rif ) ) { return false; }

        $cy_now = (int) wp_date( 'Y', $now );
        $cy_rif = (int) wp_date( 'Y', $rif );
        if ( $anno === $cy_now || $anno === $cy_rif ) { return true; }

        // Anno successivo: solo da quando il rinnovo anticipato è aperto.
        return $anno === $cy_now + 1 && wp_date( 'm-d', $now ) >= self::APERTURA_MD;
    }

    /**
     * Chi ha già un account può presentare una nuova domanda di iscrizione?
     * Solo l'ex socio archiviato o decaduto: gli altri devono usare l'area soci.
     */
    public static function puo_reiscriversi( int $uid ): bool {
        return Archivio::is_archived( $uid ) || Archivio::is_lapsed( $uid );
    }

    // ------------------------------------------------------------------
    // Pagamento PayPal
    // ------------------------------------------------------------------

    public static function paypal_url( int $user_id, int $year ): string {
        // Pre-registra una quota "pending" così è visibile nello storico, ma solo se
        // per quell'anno non c'è ancora niente: questo link si genera a ogni
        // visualizzazione dell'area soci e in ogni promemoria, e non deve toccare
        // una quota già registrata a mano.
        Quote::ensure_pending( $user_id, $year, 'paypal', 'In attesa di conferma PayPal' );

        $bid    = defined( 'GFOSS_PAYPAL_BUTTON_ID' ) ? GFOSS_PAYPAL_BUTTON_ID : '';
        $amount = Quote::default_amount();
        $params = http_build_query( [
            'hosted_button_id' => $bid,
            'amount'           => number_format( $amount, 2, '.', '' ),
            'currency_code'    => 'EUR',
            'item_name'        => "Rinnovo quota GFOSS.it APS {$year}",
            'custom'           => "renewal_{$user_id}_{$year}",
            'no_shipping'      => 1,
            'return'           => add_query_arg( [ 'msg' => 'paypal_ok' ],     home_url( '/area-soci/' ) ),
            'cancel_return'    => add_query_arg( [ 'msg' => 'paypal_cancel' ], home_url( '/area-soci/' ) ),
            'notify_url'       => rest_url( 'gfoss/v1/paypal-ipn' ),
        ] );

        return 'https://www.paypal.com/donate/?' . $params;
    }

    // ------------------------------------------------------------------
    // Promemoria email: preferenza del socio e disiscrizione
    // ------------------------------------------------------------------

    /** Il socio riceve i promemoria di rinnovo? (sì, salvo disiscrizione). */
    public static function promemoria_attivi( int $uid ): bool {
        return get_user_meta( $uid, self::META_NO_PROMEMORIA, true ) !== '1';
    }

    public static function set_promemoria( int $uid, bool $attivi ): void {
        update_user_meta( $uid, self::META_NO_PROMEMORIA, $attivi ? '0' : '1' );
    }

    /** Firma del link di disiscrizione: lega il link all'utente senza richiedere il login. */
    private static function unsub_token( int $uid ): string {
        return substr( hash_hmac( 'sha256', 'promemoria-quota|' . $uid, wp_salt( 'auth' ) ), 0, 32 );
    }

    /** Link di disiscrizione personale da mettere in fondo a ogni promemoria. */
    public static function unsub_url( int $uid ): string {
        return add_query_arg(
            [ 'action' => self::ACTION_UNSUB, 'u' => $uid, 'k' => self::unsub_token( $uid ) ],
            admin_url( 'admin-post.php' )
        );
    }

    /**
     * Disiscrizione dai promemoria.
     *
     * GET  → pagina di conferma con un pulsante: i filtri antispam che aprono i
     *        link delle email non devono disiscrivere nessuno per sbaglio.
     * POST → disiscrive. Vale anche per il "one-click" dei client di posta
     *        (header List-Unsubscribe-Post, RFC 8058).
     */
    public static function handle_unsub(): void {
        $uid = (int) ( $_GET['u'] ?? 0 );
        $key = sanitize_text_field( wp_unslash( (string) ( $_GET['k'] ?? '' ) ) );

        if ( ! $uid || ! get_userdata( $uid ) || ! hash_equals( self::unsub_token( $uid ), $key ) ) {
            wp_die( 'Link di disiscrizione non valido.', 'Disiscrizione', [ 'response' => 400 ] );
        }

        $area = '<p><a href="' . esc_url( home_url( '/area-soci/' ) ) . '">Vai all\'area soci</a></p>';

        if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
            self::set_promemoria( $uid, false );
            wp_die(
                '<h1>Disiscrizione completata</h1>'
                . '<p>Non riceverai più i promemoria email per il rinnovo della quota associativa.</p>'
                . '<p>La scadenza del rinnovo resta valida: senza il versamento entro il termine la qualifica di socio decade. '
                . 'Puoi riattivare i promemoria in qualsiasi momento dalla sezione «I tuoi dati» dell\'area soci.</p>' . $area,
                'Disiscrizione completata',
                [ 'response' => 200 ]
            );
        }

        wp_die(
            '<h1>Promemoria rinnovo quota</h1>'
            . '<p>Confermi di non voler più ricevere i promemoria email per il rinnovo della quota associativa?</p>'
            . '<form method="post" action="' . esc_url( self::unsub_url( $uid ) ) . '">'
            . '<p><button type="submit" class="button button-large">Sì, disiscrivimi</button></p></form>' . $area,
            'Promemoria rinnovo quota',
            [ 'response' => 200 ]
        );
    }
}
