<?php
/**
 * Corrispondenza tra i nomi di campo del form e le colonne del database
 *
 * Il form React e il generatore XML usano gli stessi nomi (es. role_type,
 * phone, url), mentre le tabelle usano nomi diversi (context, phone_voice,
 * online_resource_url). Prima questa traduzione era sparsa tra controller REST
 * e repository, e il generatore riceveva le righe grezze del database: molti
 * campi compilati non arrivavano nell'XML. Questa classe è l'unico punto in cui
 * la corrispondenza è definita.
 *
 * Ogni metodo accetta indifferentemente righe del database o dati del form, e
 * restituisce sempre la stessa forma: si possono quindi applicare più volte
 * senza perdere nulla.
 *
 * @package RNDT_Manager
 * @since 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Classe RNDT_Field_Map
 */
class RNDT_Field_Map {

    /**
     * Titolo e data ufficiali del thesaurus dei temi INSPIRE (GEMET).
     */
    const INSPIRE_THESAURUS_TITLE = 'GEMET - INSPIRE themes, version 1.0';
    const INSPIRE_THESAURUS_DATE  = '2008-06-01';

    /**
     * Valore di keyword_type con cui le categorie tematiche ISO sono salvate
     * nella tabella rndt_keywords.
     */
    const TOPIC_CATEGORY_TYPE = 'topicCategory';

    // =========================================================================
    // Utilità
    // =========================================================================

    /**
     * Primo valore non vuoto tra le chiavi indicate.
     *
     * @param array    $row     Riga sorgente
     * @param string[] $keys    Chiavi in ordine di preferenza
     * @param mixed    $default Valore se nessuna chiave ha un valore
     * @return mixed
     */
    private static function pick( $row, $keys, $default = '' ) {
        foreach ( $keys as $key ) {
            if ( isset( $row[ $key ] ) && '' !== $row[ $key ] ) {
                return $row[ $key ];
            }
        }
        return $default;
    }

    /**
     * Interpreta un esito di conformità salvato in modi diversi.
     *
     * La colonna degree contiene la stringa 'true' o 'false' (o NULL se non
     * valutato); dal form arriva un booleano.
     *
     * @param mixed $value Valore
     * @return bool
     */
    public static function to_bool( $value ) {
        if ( is_bool( $value ) ) {
            return $value;
        }
        return in_array( strtolower( trim( (string) $value ) ), array( 'true', '1', 't', 'yes', 'pass', 'conformant' ), true );
    }

    // =========================================================================
    // Contatti (rndt_responsible_parties)
    // =========================================================================

    /**
     * Contatto nella forma del form e del generatore XML.
     *
     * @param array $row Riga DB o dati del form
     * @return array
     */
    public static function party_from_db( $row ) {
        return array(
            'role_type'         => self::pick( $row, array( 'role_type', 'context' ), 'resource_poc' ),
            'organisation_name' => self::pick( $row, array( 'organisation_name' ) ),
            'individual_name'   => self::pick( $row, array( 'individual_name' ) ),
            'position_name'     => self::pick( $row, array( 'position_name' ) ),
            'role_code'         => self::pick( $row, array( 'role_code', 'role' ), 'pointOfContact' ),
            'phone'             => self::pick( $row, array( 'phone', 'phone_voice' ) ),
            'fax'               => self::pick( $row, array( 'fax', 'phone_fax' ) ),
            'email'             => self::pick( $row, array( 'email' ) ),
            'delivery_point'    => self::pick( $row, array( 'delivery_point' ) ),
            'city'              => self::pick( $row, array( 'city' ) ),
            'admin_area'        => self::pick( $row, array( 'admin_area' ) ),
            'postal_code'       => self::pick( $row, array( 'postal_code' ) ),
            'country'           => self::pick( $row, array( 'country' ), 'Italia' ),
            'url'               => self::pick( $row, array( 'url', 'online_resource_url' ) ),
            'ipa_code'          => self::pick( $row, array( 'ipa_code' ) ),
        );
    }

    /**
     * Contatto nelle colonne della tabella rndt_responsible_parties.
     *
     * @param array $party Dati del form o riga DB
     * @return array
     */
    public static function party_to_db( $party ) {
        $p = self::party_from_db( $party );
        return array(
            'context'             => $p['role_type'],
            'individual_name'     => $p['individual_name'] ?: null,
            'organisation_name'   => $p['organisation_name'],
            'position_name'       => $p['position_name'] ?: null,
            'role'                => $p['role_code'],
            'phone_voice'         => $p['phone'] ?: null,
            'phone_fax'           => $p['fax'] ?: null,
            'delivery_point'      => $p['delivery_point'] ?: null,
            'city'                => $p['city'] ?: null,
            'admin_area'          => $p['admin_area'] ?: null,
            'postal_code'         => $p['postal_code'] ?: null,
            'country'             => $p['country'] ?: null,
            'email'               => $p['email'] ?: null,
            'online_resource_url' => $p['url'] ?: null,
            'ipa_code'            => $p['ipa_code'] ?: null,
        );
    }

    // =========================================================================
    // Risorse online (rndt_online_resources)
    // =========================================================================

    /**
     * Risorsa online nella forma del form e del generatore XML.
     *
     * @param array $row Riga DB o dati del form
     * @return array
     */
    public static function online_resource_from_db( $row ) {
        return array(
            'url'                 => self::pick( $row, array( 'url', 'linkage_url' ) ),
            'protocol'            => self::pick( $row, array( 'protocol' ) ),
            'name'                => self::pick( $row, array( 'name' ) ),
            'description'         => self::pick( $row, array( 'description' ) ),
            'function'            => self::pick( $row, array( 'function' ) ),
            'application_profile' => self::pick( $row, array( 'application_profile' ) ),
        );
    }

    /**
     * Risorsa online nelle colonne di rndt_online_resources.
     *
     * @param array $resource Dati del form o riga DB
     * @return array
     */
    public static function online_resource_to_db( $resource ) {
        $r = self::online_resource_from_db( $resource );
        return array(
            'linkage_url'         => $r['url'],
            'protocol'            => $r['protocol'] ?: null,
            'name'                => $r['name'] ?: null,
            'description'         => $r['description'] ?: null,
            'function'            => $r['function'] ?: null,
            'application_profile' => $r['application_profile'] ?: null,
        );
    }

    // =========================================================================
    // Formati di distribuzione (rndt_distribution_formats)
    // =========================================================================

    /**
     * Formato nella forma del form.
     *
     * @param array $row Riga DB o dati del form
     * @return array
     */
    public static function format_from_db( $row ) {
        return array(
            'name'          => self::pick( $row, array( 'name', 'format_name' ) ),
            'version'       => self::pick( $row, array( 'version', 'format_version' ) ),
            'specification' => self::pick( $row, array( 'specification', 'format_spec' ) ),
        );
    }

    /**
     * Formato nelle colonne di rndt_distribution_formats.
     *
     * @param array $format Dati del form o riga DB
     * @return array
     */
    public static function format_to_db( $format ) {
        $f = self::format_from_db( $format );
        return array(
            'format_name'    => $f['name'],
            'format_version' => $f['version'] ?: null,
            'format_spec'    => $f['specification'] ?: null,
        );
    }

    // =========================================================================
    // Conformità (rndt_conformity)
    // =========================================================================

    /**
     * Dichiarazione di conformità nella forma del form.
     *
     * @param array $row Riga DB o dati del form
     * @return array
     */
    public static function conformity_from_db( $row ) {
        $pass = array_key_exists( 'pass', $row ) ? $row['pass'] : ( $row['degree'] ?? false );
        return array(
            'specification_title'     => self::pick( $row, array( 'specification_title' ) ),
            'specification_date'      => self::pick( $row, array( 'specification_date' ) ),
            'specification_date_type' => self::pick( $row, array( 'specification_date_type' ), 'publication' ),
            'explanation'             => self::pick( $row, array( 'explanation' ) ),
            'pass'                    => self::to_bool( $pass ),
        );
    }

    /**
     * Dichiarazione di conformità nelle colonne di rndt_conformity.
     *
     * @param array $conformity Dati del form o riga DB
     * @return array
     */
    public static function conformity_to_db( $conformity ) {
        $c = self::conformity_from_db( $conformity );
        return array(
            'specification_title'     => $c['specification_title'],
            'specification_date'      => $c['specification_date'] ?: null,
            'specification_date_type' => $c['specification_date_type'],
            'degree'                  => $c['pass'] ? 'true' : 'false',
            'explanation'             => $c['explanation'] ?: null,
        );
    }

    // =========================================================================
    // Operazioni del servizio (rndt_service_operations)
    // =========================================================================

    /**
     * Operazione nella forma del form.
     *
     * @param array $row Riga DB o dati del form
     * @return array
     */
    public static function operation_from_db( $row ) {
        return array(
            'operation_name' => self::pick( $row, array( 'operation_name' ) ),
            'dcp'            => self::pick( $row, array( 'dcp' ), 'WebServices' ),
            'connect_point'  => self::pick( $row, array( 'connect_point', 'connect_point_url' ) ),
            'description'    => self::pick( $row, array( 'description', 'operation_description' ) ),
        );
    }

    /**
     * Operazione nelle colonne di rndt_service_operations.
     *
     * @param array $operation Dati del form o riga DB
     * @return array
     */
    public static function operation_to_db( $operation ) {
        $o = self::operation_from_db( $operation );
        return array(
            'operation_name'        => $o['operation_name'],
            'dcp'                   => $o['dcp'],
            'connect_point_url'     => $o['connect_point'] ?: null,
            'operation_description' => $o['description'] ?: null,
        );
    }

    // =========================================================================
    // Risorse accoppiate (rndt_coupled_resources)
    // =========================================================================

    /**
     * Risorsa accoppiata nella forma del form.
     *
     * @param array $row Riga DB o dati del form
     * @return array
     */
    public static function coupled_from_db( $row ) {
        return array(
            'identifier'         => self::pick( $row, array( 'identifier' ) ),
            'title'              => self::pick( $row, array( 'title', 'resource_title' ) ),
            'url'                => self::pick( $row, array( 'url', 'resource_url' ) ),
            'linked_metadata_id' => self::pick( $row, array( 'linked_metadata_id' ), null ),
        );
    }

    /**
     * Risorsa accoppiata nelle colonne di rndt_coupled_resources.
     *
     * @param array $resource Dati del form o riga DB
     * @return array
     */
    public static function coupled_to_db( $resource ) {
        $c = self::coupled_from_db( $resource );
        return array(
            'identifier'         => $c['identifier'],
            'resource_title'     => $c['title'] ?: null,
            'resource_url'       => $c['url'] ?: null,
            'linked_metadata_id' => $c['linked_metadata_id'] ? (int) $c['linked_metadata_id'] : null,
        );
    }

    // =========================================================================
    // Parole chiave e categorie tematiche (rndt_keywords)
    // =========================================================================

    /**
     * Indica se una riga di rndt_keywords è una categoria tematica ISO.
     *
     * @param array $row Riga keyword
     * @return bool
     */
    public static function is_topic_category( $row ) {
        return isset( $row['keyword_type'] ) && self::TOPIC_CATEGORY_TYPE === $row['keyword_type'];
    }

    /**
     * Indica se una keyword appartiene al thesaurus dei temi INSPIRE.
     *
     * I temi spuntati sono salvati col nome completo del thesaurus, le keyword
     * aggiunte a mano col codice breve 'inspire'.
     *
     * @param array $row Riga keyword o dati del form
     * @return bool
     */
    public static function is_inspire_keyword( $row ) {
        $name = (string) ( $row['thesaurus_name'] ?? '' );
        return 'inspire' === strtolower( $name ) || false !== stripos( $name, 'GEMET - INSPIRE' );
    }

    /**
     * Keyword con titolo e data del thesaurus pronti per l'XML.
     *
     * La tabella non ha la colonna thesaurus_title: il titolo si ricava dal
     * nome del thesaurus. Le keyword INSPIRE (spuntate o aggiunte a mano)
     * ricevono titolo e data ufficiali, così finiscono in un unico blocco.
     *
     * @param array $row Riga keyword o dati del form
     * @return array
     */
    public static function keyword_for_xml( $row ) {
        $name = (string) ( $row['thesaurus_name'] ?? '' );
        $kw   = array(
            'keyword'             => (string) ( $row['keyword'] ?? '' ),
            'thesaurus_title'     => '',
            'thesaurus_date'      => (string) ( $row['thesaurus_date'] ?? '' ),
            'thesaurus_date_type' => (string) ( ( $row['thesaurus_date_type'] ?? '' ) ?: 'publication' ),
        );

        if ( self::is_inspire_keyword( $row ) ) {
            $kw['thesaurus_title']     = self::INSPIRE_THESAURUS_TITLE;
            $kw['thesaurus_date']      = self::INSPIRE_THESAURUS_DATE;
            $kw['thesaurus_date_type'] = 'publication';
        } elseif ( '' !== $name && 'free' !== strtolower( $name ) ) {
            $title = (string) ( $row['thesaurus_title'] ?? '' );
            if ( '' === $title ) {
                // Codice breve del form: stesso titolo che il form mostra.
                $title = 'gemet' === strtolower( $name ) ? 'GEMET - Concepts' : $name;
            }
            $kw['thesaurus_title'] = $title;
        }

        return $kw;
    }

    /**
     * Codici delle categorie tematiche ISO salvate tra le keyword.
     *
     * Le categorie sono salvate con l'etichetta italiana; qui si risale al
     * codice MD_TopicCategoryCode. Un valore che è già un codice valido viene
     * mantenuto.
     *
     * @param array $keywords Righe keyword
     * @return string[]
     */
    public static function topic_category_codes( $keywords ) {
        $codes = array();
        foreach ( (array) $keywords as $kw ) {
            if ( ! self::is_topic_category( $kw ) ) {
                continue;
            }
            $code = self::find_topic_category_code( (string) ( $kw['keyword'] ?? '' ) );
            if ( $code && ! in_array( $code, $codes, true ) ) {
                $codes[] = $code;
            }
        }
        return $codes;
    }

    /**
     * Codice di una categoria tematica a partire da etichetta o codice.
     *
     * @param string $label Etichetta italiana, inglese o codice
     * @return string|null
     */
    public static function find_topic_category_code( $label ) {
        if ( ! class_exists( 'RNDT_Topic_Categories' ) ) {
            require_once RNDT_MANAGER_PATH . 'includes/codelists/class-rndt-topic-categories.php';
        }
        $categories = RNDT_Topic_Categories::get_all();
        if ( isset( $categories[ $label ] ) ) {
            return $label;
        }
        foreach ( $categories as $code => $data ) {
            if ( ( isset( $data['it'] ) && $data['it'] === $label ) || ( isset( $data['en'] ) && $data['en'] === $label ) ) {
                return $code;
            }
        }
        return null;
    }
}
