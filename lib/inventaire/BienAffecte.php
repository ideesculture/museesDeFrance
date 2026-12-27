<?php
/**
 * Created by PhpStorm.
 * User: gautier
 * Date: 07/08/15
 * Time: 09:16
 */

require_once("BaseObjectInventaire.php");

if(is_file(__CA_APP_DIR__."/plugins/museesDeFrance/lib/inventaire/helpers/local/mapping_biensaffectes.php")) {
    require_once(__CA_APP_DIR__."/plugins/museesDeFrance/lib/inventaire/helpers/local/mapping_biensaffectes.php");
} else {
    require_once(__CA_APP_DIR__."/plugins/museesDeFrance/lib/inventaire/helpers/mapping_biensaffectes.php");
}


class BienAffecte extends BaseObjectInventaire {
    // serie of basic content properties
    //public $id;
    //public $ca_id;
    //public $numinv;
    public $numinv;
    public $numinv_sort;
    public $numinv_display;
    //public $designation;
    //public $designation_display;
    public $mode_acquisition;
    public $donateur;
    public $date_acquisition;
    public $avis;
    public $prix;
    public $date_inscription;
    public $date_inscription_display;
    public $observations;
    public $inscriptions;
    //public $materiaux;
    //public $techniques;
    //public $mesure;
    //public $etat;
    public $auteur;
    public $auteur_display;
    //public $epoque;
    //public $utilisation;
    //public $provenance;
    //public $validated;

    /** Libellés des rubriques du registre, pour les messages */
    const RUBRIQUES = [
        'numinv_display' => "numéro d'inventaire", 'designation' => "désignation", 'mode_acquisition' => "mode d'acquisition",
        'donateur' => "donateur, testateur ou vendeur", 'date_acquisition' => "date de l'acte d'acquisition et d'affectation",
        'avis' => "avis des instances scientifiques", 'prix' => "prix d'achat", 'date_inscription' => "date d'inscription au registre",
        'inscription' => "marques et inscriptions", 'materiaux' => "matières ou matériaux", 'techniques' => "techniques", 'mesures' => "mesures",
        'etat' => "état du bien au moment de l'acquisition", 'auteur' => "auteur", 'epoque' => "date ou époque",
        'utilisation' => "fonction d'usage", 'provenance' => "provenance géographique", 'observations' => "observations"
    ];

    /** Valeurs d'une clé de liste de la configuration ({a, b} ou [a, b]) */
    private static function liste($o_config, $key) {
        $v = $o_config->get($key);
        if (!is_array($v)) { $v = $o_config->getList($key); }
        if (!is_array($v)) { return []; }
        // une liste entre accolades est lue comme un tableau associatif sans valeurs
        $out = [];
        foreach ($v as $k => $item) { $out[] = (is_string($item) && ($item !== '')) ? $item : (string)$k; }
        return array_values(array_filter(array_map('trim', $out), 'strlen'));
    }

    /**
     * Rubriques exigées pour l'inscription au registre et restées vides : [colonne => libellé].
     * $o_config est la configuration du plugin ; $t_object, la notice, sert à reconnaître un inventaire rétrospectif.
     */
    function rubriquesManquantes($o_config, $t_object = null) {
        $required = self::liste($o_config, 'RubriquesObligatoires');
        $modes = self::liste($o_config, 'ModesAcquisitionRetrospectifs');
        if ($t_object && sizeof($modes) && sizeof(array_intersect((array)$t_object->get('ca_objects.AcquisitionMode', ['returnAsArray' => true, 'convertCodesToIdno' => true]), $modes))) {
            $required = self::liste($o_config, 'RubriquesObligatoiresRetrospectif');
        }
        $missing = [];
        foreach ($required as $column) {
            $value = isset($this->$column) ? (string)$this->$column : '';
            // une rubrique qui ne porte que son intitulé (« mesures : ») est vide
            $text = trim(html_entity_decode(strip_tags($value), ENT_QUOTES, 'UTF-8'));
            // le versement écrit « non renseigné » dans une rubrique vide
            if (($text === '') || (mb_strtolower($text) === 'non renseigné') || preg_match('/^[^:]{0,60}:\s*$/u', $text)) { $missing[$column] = self::RUBRIQUES[$column] ?? $column; }
        }
        return $missing;
    }

    function __construct($num = null)
    {
        $this->tablename = "inventaire_inventaire";
        $this->fields = array("ca_id", "numinv","numinv_sort","numinv_display", "designation", "designation_display", "mode_acquisition", "donateur", "date_acquisition", "avis", "prix", "date_inscription", "date_inscription_display", "observations", "inscription", "materiaux", "techniques", "mesures", "etat", "auteur", "auteur_display", "epoque", "utilisation","provenance","validated");

        $this->mapping = getMappingBiensAffectes();

        parent::__construct($num);
    }

    function getHtmlTableHeaderRow() {
        return "<thead><tr><th class='list-header-unsorted'>Numéro d'inventaire</th><th class='list-header-unsorted'>Désignation</th><th class='list-header-unsorted'>Auteur</th><th class='list-header-unsorted'>Date d'inscription</th><th class='list-header-nosort'></th></tr></thead>";
    }
}