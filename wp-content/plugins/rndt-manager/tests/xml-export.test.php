<?php
/**
 * Test end-to-end: salvataggio dal form -> export XML.
 *
 * Simula quello che fa l'editor: invia al controller REST i dati con i nomi
 * di campo del form React, poi carica la scheda dal repository come fa
 * l'endpoint di export e genera l'XML. Per ogni campo compilato verifica che
 * il valore compaia nell'elemento ISO 19139 giusto e che il form lo rilegga.
 *
 * Uso: php tests/xml-export.test.php
 *
 * @package RNDT_Manager
 */

require __DIR__ . '/bootstrap.php';

/**
 * Salva un payload del form, lo ricarica e restituisce XML e dati riletti.
 *
 * @param array $payload Dati come li invia il form
 * @return array{xpath: DOMXPath, xml: string, item: array, model: RNDT_Metadata_Model}
 */
function rndt_test_save_and_export( $payload ) {
    RNDT_Database::reset();
    $controller = new RNDT_REST_Metadata();

    // Salvataggio come dal pulsante "Salva" del form.
    $response = $controller->create_item( new WP_REST_Request( $payload ) );
    if ( is_wp_error( $response ) ) {
        throw new RuntimeException( 'Salvataggio fallito: ' . $response->get_error_message() );
    }
    $item = $response->get_data();

    // Export come dall'endpoint export/{id}.
    $model = RNDT_Metadata_Repository::get_instance()->find( $item['id'] );
    $xml   = ( new RNDT_XML_Generator() )->generate( $model );

    $doc = new DOMDocument();
    $doc->loadXML( $xml );
    $xpath = new DOMXPath( $doc );
    $xpath->registerNamespace( 'gmd', 'http://www.isotc211.org/2005/gmd' );
    $xpath->registerNamespace( 'gco', 'http://www.isotc211.org/2005/gco' );
    $xpath->registerNamespace( 'srv', 'http://www.isotc211.org/2005/srv' );
    $xpath->registerNamespace( 'gml', 'http://www.opengis.net/gml/3.2' );
    $xpath->registerNamespace( 'xlink', 'http://www.w3.org/1999/xlink' );

    return compact( 'xpath', 'xml', 'item', 'model' );
}

/**
 * Verifica che un'espressione XPath trovi il valore atteso.
 *
 * @param DOMXPath $xpath    Documento
 * @param string   $expr     Espressione XPath
 * @param string   $expected Testo atteso (vuoto = basta che esista)
 * @param string   $label    Nome del campo per il messaggio
 */
function rndt_assert_xpath( $xpath, $expr, $expected, $label ) {
    $values = array();
    foreach ( $xpath->query( $expr ) as $node ) {
        $values[] = trim( $node->nodeValue );
    }
    $ok = '' === $expected ? ! empty( $values ) : in_array( (string) $expected, $values, true );
    rndt_assert( $ok, "XML: $label" . ( $ok ? '' : ' (trovato: ' . ( $values ? implode( ' | ', $values ) : 'nulla' ) . ')' ) );
}

// ============================================================================
// Dataset completo
// ============================================================================

echo "Dataset con tutti i campi del form\n";

$dataset = array(
    'resource_type'                 => 'dataset',
    'title'                         => 'Carta tecnica comunale',
    'alternate_title'               => 'CTC',
    'abstract'                      => 'Carta tecnica in scala 1:2000.',
    'purpose'                       => 'Base cartografica per la pianificazione.',
    'status'                        => 'completed',
    'edition'                       => '2026',
    'series_name'                   => 'Cartografia di base',
    'series_issue'                  => '3',
    'resource_identifier'           => 'c_l840:ctc-2026',
    'resource_identifier_codespace' => 'c_l840',
    'resource_language'             => 'ita',
    'character_set'                 => 'utf8',
    'spatial_representation_type'   => 'vector',
    'date_creation'                 => '2026-01-10',
    'date_publication'              => '2026-03-01',
    'date_revision'                 => '2026-06-30',
    'temporal_extent_begin'         => '2025-01-01',
    'temporal_extent_end'           => '2025-12-31',
    'maintenance_frequency'         => 'annually',
    'bbox_west'                     => 11.45,
    'bbox_east'                     => 11.62,
    'bbox_south'                    => 45.49,
    'bbox_north'                    => 45.60,
    'geographic_description'        => 'Comune di Vicenza',
    'lineage'                       => 'Restituzione aerofotogrammetrica del volo 2025.',
    'equivalent_scale'              => 2000,
    'distance_value'                => 0.5,
    'distance_uom'                  => 'm',
    'use_limitation'                => 'Nessuna limitazione',
    'access_constraints'            => 'otherRestrictions',
    'use_constraints'               => 'otherRestrictions',
    'other_constraints'             => 'Licenza CC-BY 4.0',
    'classification'                => 'unclassified',
    'reference_system_code'         => 'EPSG:6707',
    'reference_system_code_space'   => 'http://www.epsg-registry.org',
    'metadata_language'             => 'ita',
    'metadata_character_set'        => 'utf8',
    'metadata_date'                 => '2026-12-20',
    'keywords'                      => array(
        array( 'keyword' => 'cartografia', 'thesaurus_name' => 'free', 'thesaurus_title' => '' ),
        array( 'keyword' => 'Edifici', 'thesaurus_name' => 'inspire', 'thesaurus_title' => 'GEMET - INSPIRE themes' ),
    ),
    'inspire_themes'                => array( 'rs' ),
    'topic_categories'              => array( 'boundaries', 'planningCadastre' ),
    'responsible_parties'           => array(
        array(
            'role_type'         => 'metadata_contact',
            'organisation_name' => 'Comune di Vicenza - SIT',
            'individual_name'   => 'Ufficio SIT',
            'position_name'     => 'Responsabile SIT',
            'role_code'         => 'pointOfContact',
            'phone'             => '+39 0444 000000',
            'fax'               => '+39 0444 000001',
            'email'             => 'sit@example.org',
            'delivery_point'    => 'Corso Palladio 98',
            'city'              => 'Vicenza',
            'postal_code'       => '36100',
            'country'           => 'Italia',
            'url'               => 'https://www.example.org',
        ),
        array(
            'role_type'         => 'resource_poc',
            'organisation_name' => 'Comune di Vicenza - Urbanistica',
            'role_code'         => 'owner',
            'email'             => 'urbanistica@example.org',
        ),
        array(
            'role_type'         => 'distributor',
            'organisation_name' => 'Comune di Vicenza - Distribuzione',
            'role_code'         => 'distributor',
            'email'             => 'dati@example.org',
        ),
    ),
    'online_resources'              => array(
        array(
            'url'         => 'https://sit.example.org/geoserver/wms',
            'protocol'    => 'OGC:WMS',
            'name'        => 'sitvi:ctc',
            'description' => 'Servizio di visualizzazione',
            'function'    => 'information',
        ),
    ),
    'distribution_formats'          => array(
        array( 'name' => 'ESRI Shapefile', 'version' => '1.0', 'specification' => 'ESRI white paper' ),
    ),
    'conformity'                    => array(
        array(
            'specification_title'     => 'Regolamento (UE) N. 1089/2010',
            'specification_date'      => '2010-12-08',
            'specification_date_type' => 'publication',
            'explanation'             => 'Vedere la specifica citata',
            'pass'                    => true,
        ),
        array(
            'specification_title'     => 'Specifica interna',
            'specification_date'      => '2020-01-01',
            'specification_date_type' => 'publication',
            'explanation'             => 'Non conforme',
            'pass'                    => false,
        ),
    ),
);

$r = rndt_test_save_and_export( $dataset );
$x = $r['xpath'];
$id = '/gmd:MD_Metadata/gmd:identificationInfo/gmd:MD_DataIdentification';
$ci = "$id/gmd:citation/gmd:CI_Citation";

rndt_assert_xpath( $x, "$ci/gmd:title/gco:CharacterString", 'Carta tecnica comunale', 'titolo' );
rndt_assert_xpath( $x, "$ci/gmd:alternateTitle/gco:CharacterString", 'CTC', 'titolo alternativo' );
rndt_assert_xpath( $x, "$ci/gmd:edition/gco:CharacterString", '2026', 'edizione' );
rndt_assert_xpath( $x, "$ci/gmd:series/gmd:CI_Series/gmd:name/gco:CharacterString", 'Cartografia di base', 'nome serie' );
rndt_assert_xpath( $x, "$ci/gmd:series/gmd:CI_Series/gmd:issueIdentification/gco:CharacterString", '3', 'numero serie' );
rndt_assert_xpath( $x, "$ci/gmd:identifier/gmd:RS_Identifier/gmd:code/gco:CharacterString", 'c_l840:ctc-2026', 'identificativo risorsa' );
rndt_assert_xpath( $x, "$ci/gmd:identifier/gmd:RS_Identifier/gmd:codeSpace/gco:CharacterString", 'c_l840', 'codespace identificativo' );
rndt_assert_xpath( $x, "$ci/gmd:date/gmd:CI_Date[gmd:dateType/*/@codeListValue='creation']/gmd:date/gco:Date", '2026-01-10', 'data creazione' );
rndt_assert_xpath( $x, "$ci/gmd:date/gmd:CI_Date[gmd:dateType/*/@codeListValue='publication']/gmd:date/gco:Date", '2026-03-01', 'data pubblicazione' );
rndt_assert_xpath( $x, "$ci/gmd:date/gmd:CI_Date[gmd:dateType/*/@codeListValue='revision']/gmd:date/gco:Date", '2026-06-30', 'data revisione' );
rndt_assert_xpath( $x, "$id/gmd:abstract/gco:CharacterString", 'Carta tecnica in scala 1:2000.', 'abstract' );
rndt_assert_xpath( $x, "$id/gmd:purpose/gco:CharacterString", 'Base cartografica per la pianificazione.', 'scopo' );
rndt_assert_xpath( $x, "$id/gmd:status/gmd:MD_ProgressCode/@codeListValue", 'completed', 'stato' );
rndt_assert_xpath( $x, "$id/gmd:resourceMaintenance//gmd:MD_MaintenanceFrequencyCode/@codeListValue", 'annually', 'frequenza aggiornamento' );
rndt_assert_xpath( $x, "$id/gmd:spatialRepresentationType/*/@codeListValue", 'vector', 'tipo rappresentazione spaziale' );
rndt_assert_xpath( $x, "$id/gmd:spatialResolution//gmd:denominator/gco:Integer", '2000', 'risoluzione: scala equivalente' );
rndt_assert_xpath( $x, "$id/gmd:spatialResolution//gmd:distance/gco:Distance", '0.5', 'risoluzione: distanza' );
rndt_assert_xpath( $x, "$id/gmd:spatialResolution//gmd:distance/gco:Distance/@uom", 'm', 'risoluzione: unità' );
rndt_assert_xpath( $x, "$id/gmd:language/gmd:LanguageCode/@codeListValue", 'ita', 'lingua risorsa' );
rndt_assert_xpath( $x, "$id/gmd:characterSet/gmd:MD_CharacterSetCode/@codeListValue", 'utf8', 'set di caratteri risorsa' );
rndt_assert_xpath( $x, "$id/gmd:topicCategory/gmd:MD_TopicCategoryCode", 'boundaries', 'categoria tematica 1' );
rndt_assert_xpath( $x, "$id/gmd:topicCategory/gmd:MD_TopicCategoryCode", 'planningCadastre', 'categoria tematica 2' );
rndt_assert( 0 === $x->query( "$id/gmd:descriptiveKeywords//gmd:keyword[gco:CharacterString='Confini']" )->length, 'XML: le categorie tematiche non finiscono tra le parole chiave' );
rndt_assert_xpath( $x, "$id/gmd:descriptiveKeywords//gmd:keyword/gco:CharacterString", 'cartografia', 'parola chiave libera' );
rndt_assert_xpath( $x, "$id/gmd:descriptiveKeywords/gmd:MD_Keywords[gmd:keyword/gco:CharacterString='Sistemi di coordinate']/gmd:thesaurusName//gmd:title/gco:CharacterString", 'GEMET - INSPIRE themes, version 1.0', 'tema INSPIRE con thesaurus' );
rndt_assert_xpath( $x, "$id/gmd:descriptiveKeywords/gmd:MD_Keywords[gmd:keyword/gco:CharacterString='Edifici']/gmd:thesaurusName//gmd:title/gco:CharacterString", 'GEMET - INSPIRE themes, version 1.0', 'keyword INSPIRE a mano con thesaurus' );
rndt_assert_xpath( $x, "$id/gmd:resourceConstraints/gmd:MD_LegalConstraints/gmd:useLimitation/gco:CharacterString", 'Nessuna limitazione', 'limitazione d\'uso' );
rndt_assert_xpath( $x, "$id/gmd:resourceConstraints/gmd:MD_LegalConstraints/gmd:accessConstraints/*/@codeListValue", 'otherRestrictions', 'vincoli di accesso' );
rndt_assert_xpath( $x, "$id/gmd:resourceConstraints/gmd:MD_LegalConstraints/gmd:otherConstraints/gco:CharacterString", 'Licenza CC-BY 4.0', 'altri vincoli' );
rndt_assert_xpath( $x, "$id/gmd:resourceConstraints/gmd:MD_SecurityConstraints/gmd:classification/*/@codeListValue", 'unclassified', 'classificazione sicurezza' );
rndt_assert_xpath( $x, "$id/gmd:extent//gmd:westBoundLongitude/gco:Decimal", '11.45', 'bbox ovest' );
rndt_assert_xpath( $x, "$id/gmd:extent//gmd:northBoundLatitude/gco:Decimal", '45.6', 'bbox nord' );
rndt_assert_xpath( $x, "$id/gmd:extent//gmd:EX_GeographicDescription//gmd:code/gco:CharacterString", 'Comune di Vicenza', 'descrizione geografica' );
rndt_assert_xpath( $x, "$id/gmd:extent//gmd:temporalElement//gml:beginPosition", '2025-01-01', 'estensione temporale inizio' );
rndt_assert_xpath( $x, "$id/gmd:extent//gmd:temporalElement//gml:endPosition", '2025-12-31', 'estensione temporale fine' );
rndt_assert_xpath( $x, "$id/gmd:pointOfContact//gmd:organisationName/gco:CharacterString", 'Comune di Vicenza - Urbanistica', 'punto di contatto risorsa' );
rndt_assert_xpath( $x, "$id/gmd:pointOfContact//gmd:role/*/@codeListValue", 'owner', 'ruolo punto di contatto' );

$md = '/gmd:MD_Metadata';
rndt_assert_xpath( $x, "$md/gmd:contact//gmd:organisationName/gco:CharacterString", 'Comune di Vicenza - SIT', 'contatto metadato: ente' );
rndt_assert_xpath( $x, "$md/gmd:contact//gmd:individualName/gco:CharacterString", 'Ufficio SIT', 'contatto metadato: persona' );
rndt_assert_xpath( $x, "$md/gmd:contact//gmd:positionName/gco:CharacterString", 'Responsabile SIT', 'contatto metadato: posizione' );
rndt_assert_xpath( $x, "$md/gmd:contact//gmd:voice/gco:CharacterString", '+39 0444 000000', 'contatto metadato: telefono' );
rndt_assert_xpath( $x, "$md/gmd:contact//gmd:facsimile/gco:CharacterString", '+39 0444 000001', 'contatto metadato: fax' );
rndt_assert_xpath( $x, "$md/gmd:contact//gmd:electronicMailAddress/gco:CharacterString", 'sit@example.org', 'contatto metadato: email' );
rndt_assert_xpath( $x, "$md/gmd:contact//gmd:city/gco:CharacterString", 'Vicenza', 'contatto metadato: città' );
rndt_assert_xpath( $x, "$md/gmd:contact//gmd:onlineResource//gmd:URL", 'https://www.example.org', 'contatto metadato: sito web' );
rndt_assert_xpath( $x, "$md/gmd:language/gmd:LanguageCode/@codeListValue", 'ita', 'lingua metadato' );
rndt_assert_xpath( $x, "$md/gmd:dateStamp/*", '2026-12-20', 'data metadato' );
rndt_assert_xpath( $x, "$md/gmd:referenceSystemInfo//gmd:code/gco:CharacterString", 'EPSG:6707', 'sistema di riferimento' );
rndt_assert_xpath( $x, "$md/gmd:referenceSystemInfo//gmd:codeSpace/gco:CharacterString", 'http://www.epsg-registry.org', 'codespace sistema di riferimento' );

$dist = "$md/gmd:distributionInfo/gmd:MD_Distribution";
rndt_assert_xpath( $x, "$dist/gmd:distributionFormat//gmd:name/gco:CharacterString", 'ESRI Shapefile', 'formato distribuzione' );
rndt_assert_xpath( $x, "$dist/gmd:distributionFormat//gmd:version/gco:CharacterString", '1.0', 'versione formato' );
rndt_assert_xpath( $x, "$dist/gmd:distributor//gmd:organisationName/gco:CharacterString", 'Comune di Vicenza - Distribuzione', 'distributore' );
rndt_assert_xpath( $x, "$dist/gmd:transferOptions//gmd:linkage/gmd:URL", 'https://sit.example.org/geoserver/wms', 'risorsa online: URL' );
rndt_assert_xpath( $x, "$dist/gmd:transferOptions//gmd:protocol/gco:CharacterString", 'OGC:WMS', 'risorsa online: protocollo' );
rndt_assert_xpath( $x, "$dist/gmd:transferOptions//gmd:name/gco:CharacterString", 'sitvi:ctc', 'risorsa online: nome' );

$dq = "$md/gmd:dataQualityInfo/gmd:DQ_DataQuality";
rndt_assert_xpath( $x, "$dq/gmd:lineage//gmd:statement/gco:CharacterString", 'Restituzione aerofotogrammetrica del volo 2025.', 'genealogia' );
rndt_assert_xpath( $x, "$dq/gmd:report//gmd:specification//gmd:title/gco:CharacterString", 'Regolamento (UE) N. 1089/2010', 'conformità: specifica' );
rndt_assert_xpath( $x, "$dq/gmd:report//gmd:DQ_ConformanceResult[gmd:specification//gmd:title/gco:CharacterString='Regolamento (UE) N. 1089/2010']/gmd:pass/gco:Boolean", 'true', 'conformità: esito conforme' );
rndt_assert_xpath( $x, "$dq/gmd:report//gmd:DQ_ConformanceResult[gmd:specification//gmd:title/gco:CharacterString='Specifica interna']/gmd:pass/gco:Boolean", 'false', 'conformità: esito non conforme' );

// Il form, riaprendo la scheda, deve ritrovare quello che ha salvato.
$item = $r['item'];
foreach ( array( 'alternate_title', 'purpose', 'status', 'edition', 'series_name', 'series_issue', 'lineage', 'equivalent_scale', 'reference_system_code_space' ) as $field ) {
    rndt_assert( (string) ( $item[ $field ] ?? '' ) === (string) $dataset[ $field ], "form: rilegge $field" );
}
rndt_assert( ( $item['topic_categories'] ?? array() ) === $dataset['topic_categories'], 'form: rilegge le categorie tematiche' );
rndt_assert( ( $item['conformity'][1]['pass'] ?? null ) === false, 'form: rilegge "non conforme" come non conforme' );

// La validazione della scheda salvata (pulsante Valida) deve passare.
$validation = ( new RNDT_Validator() )->validate( $r['model'], false );
rndt_assert( $validation['valid'], 'validazione della scheda salvata' . ( $validation['valid'] ? '' : ': ' . wp_json_encode( $validation['errors'] ) ) );

// ============================================================================
// Servizio
// ============================================================================

echo "\nServizio di visualizzazione\n";

$service = array(
    'resource_type'        => 'service',
    'title'                => 'Servizio WMS SIT',
    'abstract'             => 'Servizio di visualizzazione.',
    'resource_identifier'  => 'c_l840:wms-sit',
    'metadata_language'    => 'ita',
    'date_publication'     => '2026-03-01',
    'service_type'         => 'view',
    'service_type_version' => 'WMS 1.3.0',
    'coupling_type'        => 'tight',
    'bbox_west'            => 11.45,
    'bbox_east'            => 11.62,
    'bbox_south'           => 45.49,
    'bbox_north'           => 45.60,
    'use_constraints'      => 'otherRestrictions',
    'other_constraints'    => 'Nessuna condizione',
    'keywords'             => array(
        array( 'keyword' => 'infoMapAccessService', 'thesaurus_name' => 'free', 'thesaurus_title' => '' ),
        array( 'keyword' => 'Edifici', 'thesaurus_name' => 'inspire', 'thesaurus_title' => 'GEMET - INSPIRE themes' ),
    ),
    'responsible_parties'  => array(
        array( 'role_type' => 'metadata_contact', 'organisation_name' => 'Comune di Vicenza', 'role_code' => 'pointOfContact', 'email' => 'sit@example.org' ),
        array( 'role_type' => 'resource_poc', 'organisation_name' => 'Comune di Vicenza', 'role_code' => 'custodian', 'email' => 'sit@example.org' ),
    ),
    'service_operations'   => array(
        array( 'operation_name' => 'GetMap', 'dcp' => 'WebServices', 'connect_point' => 'https://sit.example.org/geoserver/wms' ),
    ),
    'coupled_resources'    => array(
        array( 'identifier' => 'https://sit.example.org/csw?id=abc', 'title' => 'Carta tecnica comunale' ),
    ),
);

$r = rndt_test_save_and_export( $service );
$x = $r['xpath'];
$si = '/gmd:MD_Metadata/gmd:identificationInfo/srv:SV_ServiceIdentification';

rndt_assert_xpath( $x, "$si/srv:serviceType/gco:LocalName", 'view', 'tipo servizio' );
rndt_assert_xpath( $x, "$si/srv:serviceTypeVersion/gco:CharacterString", 'WMS 1.3.0', 'versione servizio' );
rndt_assert_xpath( $x, "$si/srv:couplingType/*/@codeListValue", 'tight', 'tipo accoppiamento' );
rndt_assert_xpath( $x, "$si/srv:containsOperations//srv:operationName/gco:CharacterString", 'GetMap', 'operazione' );
rndt_assert_xpath( $x, "$si/srv:containsOperations//srv:connectPoint//gmd:URL", 'https://sit.example.org/geoserver/wms', 'punto di accesso operazione' );
rndt_assert_xpath( $x, "$si/srv:operatesOn/@xlink:href", 'https://sit.example.org/csw?id=abc', 'risorsa accoppiata: identificativo' );
rndt_assert_xpath( $x, "$si/srv:operatesOn/@xlink:title", 'Carta tecnica comunale', 'risorsa accoppiata: titolo' );
rndt_assert_xpath( $x, '/gmd:MD_Metadata/gmd:contact//gmd:organisationName/gco:CharacterString', 'Comune di Vicenza', 'contatto metadato' );

$item = $r['item'];
rndt_assert( count( $item['service_operations'] ?? array() ) === 1, 'form: rilegge le operazioni del servizio' );
rndt_assert( ( $item['service_operations'][0]['connect_point'] ?? '' ) === 'https://sit.example.org/geoserver/wms', 'form: rilegge il punto di accesso' );
rndt_assert( ( $item['coupled_resources'][0]['title'] ?? '' ) === 'Carta tecnica comunale', 'form: rilegge le risorse accoppiate' );

$validation = ( new RNDT_Validator() )->validate( $r['model'], false );
rndt_assert( $validation['valid'], 'validazione del servizio salvato' . ( $validation['valid'] ? '' : ': ' . wp_json_encode( $validation['errors'] ) ) );

// ============================================================================
// Controllo sul file prodotto
// ============================================================================

echo "\nControllo degli elementi obbligatori nel file XML\n";

$r = rndt_test_save_and_export( $dataset );
rndt_assert( array() === RNDT_Validator::missing_xml_elements( $r['xml'], 'dataset' ), 'XML completo: nessun elemento mancante' );

// Lo stesso XML senza contatto del metadato e senza genealogia.
$broken = preg_replace( '#<gmd:contact\b[^>]*>.*?</gmd:contact>#s', '', $r['xml'] );
$broken = preg_replace( '#<gmd:lineage\b[^>]*>.*?</gmd:lineage>#s', '', $broken );
$missing = RNDT_Validator::missing_xml_elements( $broken, 'dataset' );
rndt_assert( in_array( 'Contatto del metadato', $missing, true ), 'segnala il contatto del metadato mancante' );
rndt_assert( in_array( 'Genealogia (lineage)', $missing, true ), 'segnala la genealogia mancante' );
rndt_assert( 2 === count( $missing ), 'non segnala altro (trovati: ' . implode( ', ', $missing ) . ')' );

rndt_test_done();
