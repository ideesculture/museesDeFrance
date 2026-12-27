<?php
require_once(__CA_APP_DIR__."/plugins/museesDeFrance/controllers/FichiersController.php");
if(__CollectiveAccess_Schema_Rev__>=178) { $vb_prefix = true;} else { $vb_prefix = false;}
require_once __CA_APP_DIR__ . "/plugins/museesDeFrance/lib/inventaire/BienAffecte.php";
require_once __CA_APP_DIR__ . "/plugins/museesDeFrance/lib/inventaire/RegistreBiensAffectes.php";
require_once __CA_APP_DIR__ . "/plugins/museesDeFrance/lib/inventaire/InventaireStorageGuard.php";
require_once __CA_MODELS_DIR__ . "/ca_objects.php";


/**
 * Execute the given command by displaying console output live to the user.
 *  @param  string  cmd          :  command to be executed
 *  @return array   exit_status  :  exit status of the executed command
 *                  output       :  console output of the executed command
 */
function liveExecuteWkhtmlToPdfCommand($cmd)
{

    while (@ ob_end_flush()); // end all output buffers if any

    $proc = popen("$cmd 2>&1 ; echo Exit status : $?", 'r');

    $live_output     = "";
    $complete_output = "";

    while (!feof($proc))
    {
        $live_output     = fread($proc, 500);
        $complete_output = $complete_output . $live_output;
        $live_output=str_replace(["[","]",">","="],"",$live_output);
        $live_output=str_replace("      ","  ",$live_output);
        $live_output=str_replace("     ","  ",$live_output);
        $live_output=str_replace("    ","  ",$live_output);
        $live_output=str_replace("   ","  ",$live_output);
        $live_output=str_replace("  "," ",$live_output);
        $live_output=str_replace("  "," ",$live_output);
        //$live_output=str_replace(" ",".",$live_output);
        if($live_output != " " && $live_output !="") {
            echo "$live_output<br/>";
        }
        @ flush();
    }

    pclose($proc);

    // get exit status
    preg_match('/[0-9]+$/', $complete_output, $matches);

    // return exit status and intended output
    return array (
        'exit_status'  => intval($matches[0]),
        'output'       => str_replace("Exit status : " . $matches[0], '', $complete_output)
    );
}

class InventaireBiensAffectesController extends ActionController {
    use InventaireStorageGuard;

    private $opo_config;
    private $opo_external_app_config;

    # -------------------------------------------------------
    #
    # -------------------------------------------------------
    public function __construct(&$po_request, &$po_response, $pa_view_paths = null) {
        parent::__construct($po_request, $po_response, $pa_view_paths);

        // Global vars for all children views
        $this->view->setVar('plugin_dir', __CA_BASE_DIR__ . "/app/plugins/museesDeFrance");
        $this->view->setVar('plugin_url', __CA_URL_ROOT__ . "/app/plugins/museesDeFrance");
        $this->opo_external_app_config = Configuration::load(__CA_CONF_DIR__.'/external_applications.conf');

        $ps_plugin_path = __CA_BASE_DIR__ . "/app/plugins/museesDeFrance";

        if (file_exists($ps_plugin_path . '/conf/local/museesDeFrance.conf')) {
            $this->opo_config = Configuration::load($ps_plugin_path . '/conf/local/museesDeFrance.conf');
        } else {
            $this->opo_config = Configuration::load($ps_plugin_path . '/conf/museesDeFrance.conf');
        }

    }

    public function Index() {
        if (!$this->storageReady()) { return; }
        // Check if draft parameter is strictly equal to 0, every other value allows to display drafts
        $vb_hide_drafts = false;
        if (($this->request->getParameter("draft", pInteger) === "0") || ($this->request->getParameter("hidedrafts", pString) === "on")) {
            $vb_hide_drafts = true;
        }
        $this->view->setVar("hide_drafts", $vb_hide_drafts);

        $year = $this->request->getParameter("year", pString);
        $this->view->setVar("year", $year);

        $num_start = $this->request->getParameter("num_start", pString);
        $this->view->setVar("num_start", $num_start);

        $designation = $this->request->getParameter("designation", pString);
        $this->view->setVar("designation", $designation);

        $vt_registre = new RegistreBiensAffectes();
        $this->view->setVar("registre", $vt_registre);

        if (in_array(
            $this->opo_request->getUserID(),
            $this->opo_config->get('ValidatorsIDs')
        )) {
            $this->view->setVar("validator", true);
        } else {
            $this->view->setVar("validator", false);
        }

        $this->render('inventaireBiensAffectes/inventaire_biens_affectes_index_html.php');
    }

    public function Photos() {
        if (!$this->storageReady()) { return; }
        $vt_registre = new RegistreBiensAffectes();
        $this->view->setVar("registre", $vt_registre);

        $this->view->setVar('objects_nb', $vt_registre->count());
        $this->render('inventaireBiensAffectes/inventaire_biens_affectes_photos_html.php');
    }

    public function Transfer() {
        if (!$this->storageReady()) { return; }
        $vs_object_id = $this->request->getParameter("id", pInteger);

        $vt_object = new ca_objects($vs_object_id);

        $vs_idno = $vt_object->get("idno");
        $vs_name = $vt_object->get("ca_objects.preferred_labels.name");

        $vo_bienaffecte = new BienAffecte();
        //var_dump($vo_bienaffecte);die();
        $vo_bienaffecte->loadByCaID($vs_object_id);
        $vo_bienaffecte->fill($vt_object);
        $vo_bienaffecte->save();
        $vo_bienaffecte->copyPhoto($vt_object);

        $this->view->setVar('idno', $vs_idno);
        $this->view->setVar('name', $vs_name);
        $this->view->setVar('id', $vs_object_id);
        $this->view->setVar('object', $vo_bienaffecte);
        $this->view->setVar('missing', $vo_bienaffecte->rubriquesManquantes($this->opo_config, $vt_object));
        $this->render('inventaireBiensAffectes/inventaire_biens_affectes_transfer_html.php');
    }

    public function TransferSetAjax() {
        if (!$this->storageReady()) { return; }
        // Force error_reporting if errors are printed on screen
        error_reporting(E_ALL & ~E_NOTICE & ~E_DEPRECATED & ~E_STRICT);

        $vs_set_id = $this->request->getParameter("id", pInteger);

        $vt_set = new ca_sets($vs_set_id);

        $va_object_ids   = array_keys($vt_set->getItemRowIDs());
        $progression     = 0;
        $max_progression = count($va_object_ids);

        //type octet-stream. make sure apache does not gzip this type, else it would get buffered
        header('Content-Type: text/octet-stream');
        header('Cache-Control: no-cache'); // recommended to prevent caching of event data.

        foreach ($va_object_ids as $vs_object_id) {
            // Progress
            $d = array('message' => "Transfert des objets depuis l'ensemble " . $vs_set_id, 'progress' => round($progression / $max_progression, 2) * 100);
            echo json_encode($d) . PHP_EOL;
            ob_flush();
            flush();

            $vt_object = new ca_objects($vs_object_id);

            $vs_idno = $vt_object->get("idno");
            $vs_name = $vt_object->get("ca_objects.preferred_labels.name");

            $vo_bienaffecte = new BienAffecte();
            //var_dump($vo_bienaffecte);die();
            $vo_bienaffecte->loadByCaID($vs_object_id);
            $vo_bienaffecte->fill($vt_object);
            $vo_bienaffecte->save();
            $vo_bienaffecte->copyPhoto($vt_object);
            $progression++;
        }
        // Progress end
        $d = array('message' => "Transfert des objets depuis l'ensemble " . $vs_set_id, 'progress' => 100);
        echo json_encode($d) . PHP_EOL;
        ob_flush();
        flush();

        exit();
    }

    public function Bulletiner() {
        if (!$this->storageReady()) { return; }
        $vn_revue_id = $this->request->getParameter("id", pInteger);

        $vt_revue = new ca_objects($vn_revue_id);

        $vt_sl_search = new ObjectSearch();
        // Récupère les enfants déjà présents
        $qr_results = $vt_sl_search->search('ca_objects.parent_id:"' . $vn_revue_id . '"');

    }

    public function TransferSet() {
        if (!$this->storageReady()) { return; }
        $vs_set_id = $this->request->getParameter("id", pInteger);

        $this->view->setVar('id', $vs_set_id);

        $this->render('inventaireBiensAffectes/inventaire_biens_affectes_transfer_set_html.php');
    }

    public function Validate() {
        if (!$this->storageReady()) { return; }
        $vs_object_id = $this->request->getParameter("object_id", pInteger);
        if (!in_array(
            $this->opo_request->getUserID(),
            $this->opo_config->get('ValidatorsIDs')
        )) {
            die("User should not been there. This incicent will be reported. Please email to <a href=\"contact@ideesculture.com\">contact@ideesculture.com</a> for more information.");
        }

        $vt_object = new ca_objects($vs_object_id);
        $vs_idno   = $vt_object->get("idno");
        $vs_name   = $vt_object->get("ca_objects.preferred_labels.name");

        $vo_bienaffecte = new BienAffecte();
        $vo_bienaffecte->loadByCaID($vs_object_id);
        // un bien dont une rubrique réglementaire manque n'est pas inscrit : retour à sa fiche de registre, avec la liste
        $va_missing = $vo_bienaffecte->rubriquesManquantes($this->opo_config, $vt_object);
        if (sizeof($va_missing)) {
            $this->view->setVar('idno', $vs_idno);
            $this->view->setVar('name', $vs_name);
            $this->view->setVar('id', $vs_object_id);
            $this->view->setVar('object', $vo_bienaffecte);
            $this->view->setVar('missing', $va_missing);
            $this->view->setVar('refused', true);
            $this->render('inventaireBiensAffectes/inventaire_biens_affectes_transfer_html.php');
            return;
        }
        $vo_bienaffecte->validate();

        $this->view->setVar('idno', $vs_idno);
        $this->view->setVar('name', $vs_name);
        $this->view->setVar('id', $vs_object_id);

        $this->render('inventaireBiensAffectes/inventaire_biens_affectes_validate_html.php');
    }

    public function ValidateAll() {
        if (!$this->storageReady()) { return; }
        $vt_registre = new RegistreBiensAffectes();
        $va_objects  = $vt_registre->getObjects();
        foreach ($va_objects as $vt_inventaire_object) {
            // les biens incomplets restent en attente d'inscription
            $vn_ca_id = (int)$vt_inventaire_object->get('ca_id');
            if (method_exists($vt_inventaire_object, 'rubriquesManquantes') && sizeof($vt_inventaire_object->rubriquesManquantes($this->opo_config, $vn_ca_id ? new ca_objects($vn_ca_id) : null))) { continue; }
            $vt_inventaire_object->validate();
        }
        exit();
    }

    public function Unvalidate() {
        if (!$this->storageReady()) { return; }
        $vs_object_id = $this->request->getParameter("id", pInteger);

        $vt_object = new ca_objects($vs_object_id);
        $vs_idno   = $vt_object->get("idno");
        $vs_name   = $vt_object->get("ca_objects.preferred_labels.name");

        $vo_bienaffecte = new BienAffecte();
        $vo_bienaffecte->loadByCaID($vs_object_id);
        $vo_bienaffecte->unvalidate();

        $this->view->setVar('idno', $vs_idno);
        $this->view->setVar('name', $vs_name);
        $this->view->setVar('id', $vs_object_id);

        $this->render('inventaireBiensAffectes/inventaire_biens_affectes_unvalidate_html.php');
    }

    public function Remove() {
        if (!$this->storageReady()) { return; }
        $vs_object_id = $this->request->getParameter("object_id", pInteger);

        $vt_object = new ca_objects($vs_object_id);
        $vs_idno   = $vt_object->get("idno");
        $vs_name   = $vt_object->get("ca_objects.preferred_labels.name");

        $vo_bienaffecte = new BienAffecte();
        $vo_bienaffecte->loadByCaID($vs_object_id);
        $vb_result = $vo_bienaffecte->delete();
        if (!$vb_result) {
            die("Impossible de supprimer un objet validé.");
        }

        //var_dump($vo_bienaffecte);
        //die();

        $this->view->setVar('idno', $vs_idno);
        $this->view->setVar('name', $vs_name);
        $this->view->setVar('id', $vs_object_id);

        $this->render('inventaireBiensAffectes/inventaire_biens_affectes_remove_html.php');
    }

    public function Modify() {
        if (!$this->storageReady()) { return; }
        $vo_bienaffecte = new BienAffecte("1");
        $vo_bienaffecte->set("epoque", "Louis XV");
        $vo_bienaffecte->set("designation", "Le titre");
        $vo_bienaffecte->save();
    }

    public function GeneratePDF() {
        if (!$this->storageReady()) { return; }
        $vt_registre = new RegistreBiensAffectes();
        $this->view->setVar("registre", $vt_registre);

        $this->view->setVar('pageWidth', "210mm");
        $this->view->setVar('pageHeight', "297mm");
        $this->view->setVar('marginTop', '1cm');
        $this->view->setVar('marginRight', '1cm');
        $this->view->setVar('marginBottom', '3cm');
        $this->view->setVar('marginLeft', '1cm');

        $vs_content = $this->render("inventaire_biens_affectes_pdf.php", true);
        //var_dump($vs_content);
        $file = __CA_APP_DIR__."/plugins/museesDeFrance/tmp/inventaire.html";
		file_put_contents($file, $vs_content);
		
		$this->render("inventaire_biens_affectes_pdfgenere.php");
    }
    
    public function GeneratePDFajax() {
        if (!$this->storageReady()) { return; }
   		$command = "cd ".__CA_APP_DIR__."/plugins/museesDeFrance/tmp/ && rm inventaire.pdf && rm inventaire.html";
		exec($command, $output);
		$command = "cd ".__CA_APP_DIR__."/plugins/museesDeFrance/tmp/ && /usr/local/bin/wkhtmltoimage --footer-right \"[page]/[topage]\" --footer-font-size 8 inventaire.html inventaire.pdf";
		exec($command, $output);

		return json_encode(["result"=>"ok", "message"=>"<p><a href='".FichiersController::url($this->request, "tmp/inventaire.pdf")."'>inventaire g&eacute;n&eacute;r&eacute;</a></p>"]);
		die();
        
    }
    # -------------------------------------------------------
    # Sidebar info handler
    # -------------------------------------------------------
    public function Info($pa_parameters) {
        return $this->render('inventaireBiensAffectes/widget_inventaire_info_html.php', true);
    }

    public function RenderPdf() {
        $wkhtmltopdf_app = $this->opo_external_app_config->get('wkhtmltopdf_app');
        // CollectiveAccess 2.0 : le réglage est une liste de chemins possibles, plus une chaîne
        if (is_array($wkhtmltopdf_app)) { $va_executables = array_filter($wkhtmltopdf_app, 'is_executable'); $wkhtmltopdf_app = reset($va_executables); }
        print "<style>html, body {font-family: monospace;}</style>";
        $command = 'cd '.__CA_APP_DIR__.'/plugins/museesDeFrance/tmp/ && '.$wkhtmltopdf_app.' --footer-right "[page]/[topage]" --footer-font-size 8 inventaire.html inventaire.pdf';
        //print $command;
        $result = liveExecuteWkhtmlToPdfCommand($command);

        if($result['exit_status'] === 0){
            // do something if command execution succeeds
            print "---------------------<br/>";
            print "<a target='_blank' href='".FichiersController::url($this->request, "tmp/inventaire.pdf")."'>Télécharger l'inventaire généré</a> <small>Attention, fichier souvent de plus 100 MO.</small>";

        } else {
            print "Error : ".$result['exit_status'];
        }
        die();
    }

}
